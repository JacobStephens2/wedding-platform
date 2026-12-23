const assert = require('node:assert/strict');
const { spawn } = require('node:child_process');
const { createInterface } = require('node:readline');
const { chromium } = require(process.env.PLAYWRIGHT_MODULE || 'playwright');

async function checkAdminMutations() {
    const fixture = spawn('php', ['-r', String.raw`
require 'vendor/autoload.php';
use Wedding\Tests\support\GiftStatusHttp;
use Wedding\Tests\support\GuestListHttp;
use Wedding\Tests\support\LocalMariaDb;

$database = new LocalMariaDb();
$guests = $gifts = null;
try {
    $database->reset();
    GuestListHttp::createSeatingSchema($database);
    GuestListHttp::seedSeating($database);
    $guests = new GuestListHttp($database);
    $gifts = new GiftStatusHttp($database);
    echo json_encode([
        'guestOrigin' => $guests->origin,
        'giftOrigin' => $gifts->origin(),
        'adminCookie' => GuestListHttp::SESSION_COOKIE,
        'rehearsalCookie' => GuestListHttp::REHEARSAL_SESSION_COOKIE,
    ], JSON_THROW_ON_ERROR) . PHP_EOL;
    fgets(STDIN);
} finally {
    $gifts?->close();
    $guests?->close();
    $database->close();
}
`], { cwd: `${__dirname}/..`, stdio: ['pipe', 'pipe', 'inherit'] });
    await withFixture(fixture, async value => {
        const { guestOrigin, giftOrigin, adminCookie, rehearsalCookie } = JSON.parse(value);
        const browser = await chromium.launch({ executablePath: process.env.CHROMIUM_PATH, timeout: 5000 });
        let context;
        try {
            context = await browser.newContext();
            await context.route('https://fonts.googleapis.com/**', route => route.fulfill({ contentType: 'text/css', body: '' }));
            await context.route(giftOrigin + '/**', route => route.continue({
                headers: { ...route.request().headers(), 'x-test-authorized': '1' },
            }));
            const page = await context.newPage();
            page.setDefaultTimeout(5000);
            const pageErrors = [];
            page.on('pageerror', error => pageErrors.push(error.message));
            const setSession = async cookie => {
                const [name, cookieValue] = cookie.split('=');
                await context.addCookies([{ name, value: cookieValue, url: guestOrigin }]);
            };

            await setSession(adminCookie);
            await page.goto(guestOrigin + '/admin-guests?rsvp=1');
            await page.locator('.ar-btn-ceremony[data-value="yes"]').click();
            await verifyPost(page, guestOrigin + '/api/admin-submit-rsvp', page.getByRole('button', { name: 'Submit RSVP' }));
            await page.getByText(/RSVP entered successfully!/).waitFor();
            await page.reload();
            await page.locator('.ar-btn-ceremony.ar-active-yes[data-value="yes"]').waitFor();

            for (const [chart, cookie, table] of [
                ['seating', adminCookie, 'Willow'],
                ['rehearsal-seating', rehearsalCookie, 'Spruce'],
            ]) {
                await setSession(cookie);
                await page.goto(guestOrigin + '/admin-' + chart);
                await page.getByPlaceholder('New table name...').fill(table);
                await verifyPost(page, guestOrigin + '/api/' + chart, page.getByRole('button', { name: 'Add Table' }));
                await page.reload();
                await page.getByRole('heading', { name: 'Table 3 — ' + table }).waitFor();
                assert.deepEqual(pageErrors, []);
            }

            await page.goto(giftOrigin + '/admin-gifts');
            const gift = page.getByRole('row').filter({ hasText: 'A vase' });
            const remove = gift.getByRole('button', { name: 'Delete', exact: true });
            const dialog = page.waitForEvent('dialog').then(prompt => prompt.dismiss());
            await Promise.all([dialog, remove.press('Enter')]);
            await page.reload();
            await gift.waitFor();

            page.once('dialog', prompt => prompt.accept());
            const [deleted] = await Promise.all([
                page.waitForResponse(response => new URL(response.url()).pathname === '/admin-gifts' && response.request().method() === 'POST'),
                remove.click(),
            ]);
            assert.equal(deleted.status(), 302);
            await page.getByText('Gift deleted.', { exact: true }).waitFor();
            await gift.waitFor({ state: 'detached' });
            assert.deepEqual(pageErrors, []);

            console.log('Admin RSVP and both seating charts submitted verified requests. Gift delete supported cancel and confirm.');
        } finally {
            try {
                await context?.close();
            } finally {
                await browser.close();
            }
        }
    });
}

async function withFixture(fixture, use) {
    const exited = new Promise(resolve => {
        fixture.once('error', resolve);
        fixture.once('close', resolve);
    });
    const output = createInterface({ input: fixture.stdout });
    try {
        const { value } = await output[Symbol.asyncIterator]().next();
        assert.ok(value, 'The disposable admin fixture did not start');
        await use(value);
    } finally {
        fixture.stdin.end();
        const status = await exited;
        output.close();
        assert.equal(status, 0);
    }
}

async function checkFixtureCleanup() {
    const fixture = spawn(process.execPath, ['-e', "console.log('ready'); process.stdin.resume();"], {
        stdio: ['pipe', 'pipe', 'inherit'],
    });
    const closed = new Promise(resolve => fixture.once('close', resolve));
    const shutdownError = new Error('Simulated browser shutdown failure');
    try {
        await assert.rejects(withFixture(fixture, async () => {
            throw shutdownError;
        }), shutdownError);
        assert.equal(fixture.exitCode, 0, 'Wait for the fixture even when browser shutdown fails');
    } finally {
        fixture.stdin.end();
        await closed;
    }
}

async function verifyPost(page, endpoint, submitter) {
    const [response] = await Promise.all([
        page.waitForResponse(reply => reply.url() === endpoint && reply.request().method() === 'POST'),
        submitter.click(),
    ]);
    assert.equal(response.status(), 200, endpoint);
    assert.ok(await response.request().headerValue('x-csrf-token'), endpoint);
    assert.equal((await response.json()).success, true, endpoint);
}

checkFixtureCleanup().then(checkAdminMutations).catch(error => {
    console.error(error);
    process.exitCode = 1;
});
