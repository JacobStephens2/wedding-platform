const assert = require('node:assert/strict');
const { spawn } = require('node:child_process');
const { createInterface } = require('node:readline');
const { chromium } = require(process.env.PLAYWRIGHT_MODULE || 'playwright');

// Guest dietary and message text must stay inert inside the tooltip title
// when a seating page rebuilds a row in the browser. This drives the real
// row builders on both seating pages with attribute-breakout payloads.
async function checkSeatingTooltips() {
    const fixture = spawn('php', ['-r', String.raw`
require 'vendor/autoload.php';
$http = new \Wedding\Tests\support\SeatingHttp();
try {
    echo $http->origin . PHP_EOL;
    fgets(STDIN);
} finally {
    $http->close();
}
`], { cwd: `${__dirname}/..`, stdio: ['pipe', 'pipe', 'inherit'] });
    const exited = new Promise(resolve => {
        fixture.once('error', resolve);
        fixture.once('close', resolve);
    });
    const output = createInterface({ input: fixture.stdout });
    const lines = output[Symbol.asyncIterator]();
    let browser;
    try {
        const { value: origin } = await lines.next();
        assert.match(origin ?? '', /^http:\/\/127\.0\.0\.1:\d+$/);
        browser = await chromium.launch({ executablePath: process.env.CHROMIUM_PATH, timeout: 5000 });
        const context = await browser.newContext();
        try {
            for (const route of ['/admin-seating', '/admin-rehearsal-seating']) {
                const page = await context.newPage();
                page.setDefaultTimeout(8000);
                await page.goto(`${origin}${route}?sample=1`);

                // The server-rendered dietary tooltip still carries its text.
                const rendered = page.locator('span[title="Vegetarian"]').first();
                await rendered.waitFor({ state: 'attached' });

                const probe = await page.evaluate(() => {
                    const dietary = '" onmouseover="window.__pwned=1';
                    const plusOneDietary = 'x"><img src=x onerror="window.__pwned=2">';
                    const message = '" onmouseover="window.__pwned=3';
                    const info = {
                        id: 9991, name: 'Probe Guest', group: 'Probe',
                        dietary, message, is_child: 0, is_infant: 0,
                        has_plus_one: 1, plus_one_name: 'Probe Plus',
                        plus_one_dietary: plusOneDietary,
                        plus_one_is_child: 0, plus_one_is_infant: 0,
                    };
                    const tableId = tables[0].id;
                    const row = buildGuestRow(info, tableId);
                    const plusOneRow = buildPlusOneRow(info);
                    document.body.append(row, plusOneRow);
                    const iconIn = (scope, text) => Array.from(scope.querySelectorAll('span'))
                        .find((span) => span.textContent === text);
                    const describe = (span) => span && {
                        title: span.title,
                        attributes: Array.from(span.attributes).map((a) => a.name).sort(),
                    };
                    // A broken-out onmouseover handler would run on this event.
                    for (const span of row.querySelectorAll('span')) {
                        span.dispatchEvent(new MouseEvent('mouseover', { bubbles: true }));
                    }
                    for (const span of plusOneRow.querySelectorAll('span')) {
                        span.dispatchEvent(new MouseEvent('mouseover', { bubbles: true }));
                    }
                    return {
                        dietary, plusOneDietary, message,
                        dietaryIcon: describe(iconIn(row, '🍽')),
                        messageIcon: describe(iconIn(row, '💬')),
                        plusOneIcon: describe(iconIn(plusOneRow, '🍽')),
                        plusOneHasImg: Boolean(plusOneRow.querySelector('img')),
                        pwned: window.__pwned || 0,
                    };
                });

                assert.equal(probe.pwned, 0, `${route}: no payload may run`);
                assert.deepEqual(probe.dietaryIcon,
                    { title: probe.dietary, attributes: ['style', 'title'] }, `${route} dietary icon`);
                assert.deepEqual(probe.messageIcon,
                    { title: probe.message, attributes: ['style', 'title'] }, `${route} message icon`);
                assert.deepEqual(probe.plusOneIcon,
                    { title: probe.plusOneDietary, attributes: ['style', 'title'] }, `${route} plus-one icon`);
                assert.equal(probe.plusOneHasImg, false, `${route}: payload must not become an element`);
                await page.close();
            }
            console.log('Seating tooltips keep guest text inert on both pages.');
        } finally {
            await context.close();
        }
    } finally {
        fixture.stdin.end();
        await exited;
        await browser?.close();
        output.close();
    }
}

checkSeatingTooltips().catch(error => {
    console.error(error);
    process.exitCode = 1;
});
