<?php

declare(strict_types=1);

namespace Wedding\Tests;

use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Wedding\Tests\support\GiftStatusHttp;
use Wedding\Tests\support\LocalMariaDb;

final class RegistryManagerEntrypointTest extends TestCase
{
    private static ?LocalMariaDb $database = null;
    private GiftStatusHttp $http;

    public static function setUpBeforeClass(): void
    {
        self::$database = new LocalMariaDb();
    }

    public static function tearDownAfterClass(): void
    {
        self::$database?->close();
        self::$database = null;
    }

    protected function setUp(): void
    {
        self::database()->reset();
        $this->http = new GiftStatusHttp(self::database());
    }

    protected function tearDown(): void
    {
        if (isset($this->http)) {
            $this->http->close();
        }
    }

    private static function database(): LocalMariaDb
    {
        return self::$database ?? throw new \LogicException('Database fixture not started');
    }

    public function testRegistryLoginReplacesTheAnonymousSession(): void
    {
        $page = $this->http->request('/admin-registry');
        self::assertSame(200, $page['status']);
        $before = self::sessionCookie($page['headers']);

        $login = $this->http->request('/admin-registry', 'POST', 'password=registry-fixture', ['Cookie: ' . $before]);
        self::assertSame(200, $login['status']);
        self::assertStringContainsString('/admin-registry?logout=1', $login['body']);
        $after = self::sessionCookie($login['headers']);
        self::assertNotSame($before, $after);

        $registry = $this->http->request('/admin-registry', headers: ['Cookie: ' . $after]);
        self::assertStringContainsString('/admin-registry?logout=1', $registry['body']);
        $anonymous = $this->http->request('/admin-registry', headers: ['Cookie: ' . $before]);
        self::assertStringContainsString('name="password"', $anonymous['body']);
    }

    public function testSecondAreaLoginKeepsTheRegistryGrant(): void
    {
        $sql = dirname(__DIR__) . '/private/sql/';
        foreach (['create_guests_table', 'add_phone_column', 'add_plus_one_columns', 'add_ceremony_reception_columns',
            'add_rehearsal_invited_column', 'add_plus_one_rehearsal_invited_column',
            'add_is_child_columns', 'add_is_infant_columns'] as $migration) {
            self::database()->pdo->exec((string) file_get_contents($sql . $migration . '.sql'));
        }

        $registry = $this->http->request('/admin-registry', 'POST', 'password=registry-fixture');
        self::assertStringContainsString('/admin-registry?logout=1', $registry['body']);
        $first = self::sessionCookie($registry['headers']);

        $rsvp = $this->http->request('/check-rsvps', 'POST', 'password=rsvp-fixture', ['Cookie: ' . $first]);
        self::assertStringContainsString('/check-rsvps?logout=1', $rsvp['body']);
        self::assertStringNotContainsString('Error loading RSVPs', $rsvp['body']);
        $second = self::sessionCookie($rsvp['headers']);
        self::assertNotSame($first, $second);

        $headers = ['Cookie: ' . $second];
        $rsvpPage = $this->http->request('/check-rsvps', headers: $headers);
        self::assertStringContainsString('/check-rsvps?logout=1', $rsvpPage['body']);
        $page = $this->http->request('/admin-registry', headers: $headers);
        self::assertStringContainsString('/admin-registry?logout=1', $page['body']);
    }

    public function testRegistryIssuesStrictHttpOnlyCookiesOnLocalHttp(): void
    {
        foreach (['/admin-registry', '/admin-house-fund', '/admin-honeymoon-fund'] as $path) {
            $page = $this->http->request($path, headers: ['Cookie: PHPSESSID=unknown-fixture']);
            self::assertSame(200, $page['status']);
            self::assertNotSame('PHPSESSID=unknown-fixture', self::sessionCookie($page['headers'], secure: false));
        }
    }

    public function testHttpsLoginAndApiUseSecureCookies(): void
    {
        $login = $this->http->request('/admin-registry', 'POST', 'password=registry-fixture', ['X-Test-Https: 1']);
        self::assertSame(200, $login['status']);
        self::assertStringContainsString('/admin-registry?logout=1', $login['body']);
        $api = $this->http->request('/api/toggle-gift-status', 'POST', '{}', ['X-Test-Tls-Proxy: 1']);
        self::assertSame(401, $api['status']);

        foreach ([$login, $api] as $response) {
            self::sessionCookie($response['headers'], secure: true);
        }
    }

    private static function sessionCookie(string $headers, ?bool $secure = null): string
    {
        if (preg_match('/^Set-Cookie: (PHPSESSID=[^;\r\n]+)([^\r\n]*)/mi', $headers, $matches) !== 1) {
            self::fail('Expected a new PHP session cookie');
        }
        self::assertNotEmpty($matches[1]);
        if ($secure !== null) {
            $attributes = array_map('trim', explode(';', strtolower($matches[2])));
            self::assertContains('httponly', $attributes);
            self::assertContains('samesite=lax', $attributes);
            self::assertSame($secure, in_array('secure', $attributes, true));
        }
        return $matches[1];
    }

    /**
     * Ten submissions covering the nine Registry manager POST handlers,
     * keyed by label. Item add and item edit share the single `title`
     * handler. Item deletion posts to the delete API endpoint instead
     * and is covered by the DeleteApi tests.
     *
     * @return array<string,array<string,mixed>>
     */
    private static function submissions(): array
    {
        return [
            'item add' => [
                'title' => 'New toaster',
                'description' => 'A toaster description',
                'url' => 'https://example.com/toaster',
                'image_url' => '',
                'price' => '30.00',
                'published' => '1',
                'most_wanted' => '0',
            ],
            'item edit' => [
                'title' => 'Renamed kettle',
                'item_id' => '1',
                'description' => 'Edited description',
                'url' => 'https://example.com/renamed-kettle',
                'image_url' => '',
                'price' => '45.00',
                'published' => '1',
                'most_wanted' => '1',
            ],
            'admin mark purchased' => [
                'admin_mark_purchased' => '1',
                'item_id' => '2',
                'purchaser_name' => 'Aunt Sue',
                'purchase_message' => 'Enjoy!',
            ],
            'bulk mark available' => [
                'bulk_mark_available' => '1',
                'unmark_ids' => ['1'],
            ],
            'bulk reorder' => [
                'bulk_reorder' => '1',
                'positions' => [1 => '2', 2 => '1'],
            ],
            'toggle purchased' => [
                'toggle_purchased' => '1',
            ],
            'toggle most wanted' => [
                'toggle_most_wanted' => '2',
            ],
            'toggle low alert' => [
                'toggle_low_alert' => '1',
            ],
            'move up' => [
                'move_up' => '2',
            ],
            'move down' => [
                'move_down' => '1',
            ],
        ];
    }

    public function testValidItemAddSucceedsAndPersists(): void
    {
        $token = $this->fetchCsrfToken();

        $response = $this->postForm(self::submissions()['item add'] + ['csrf_token' => $token]);

        self::assertSame(200, $response['status'], $response['body']);
        self::assertStringContainsString('Registry item added successfully!', $response['body']);
        $row = $this->rowByTitle('New toaster');
        self::assertSame('A toaster description', $row['description']);
        self::assertSame('https://example.com/toaster', $row['url']);
        self::assertSame('30.00', $row['price']);
        self::assertSame(1, $row['published']);
    }

    public function testValidItemEditSucceedsAndPersists(): void
    {
        $token = $this->fetchCsrfToken();

        $response = $this->postForm(self::submissions()['item edit'] + ['csrf_token' => $token]);

        self::assertSame(302, $response['status'], $response['body']);
        self::assertStringContainsString('Location: /admin-registry?updated=1', $response['headers']);
        $row = $this->row(1);
        self::assertSame('Renamed kettle', $row['title']);
        self::assertSame('Edited description', $row['description']);
        self::assertSame('45.00', $row['price']);
        self::assertSame(1, $row['most_wanted']);
    }

    public function testValidAdminMarkPurchasedSucceedsAndPersists(): void
    {
        $token = $this->fetchCsrfToken();

        $response = $this->postForm(self::submissions()['admin mark purchased'] + ['csrf_token' => $token]);

        self::assertSame(302, $response['status'], $response['body']);
        self::assertStringContainsString('Location: /admin-registry?marked=2', $response['headers']);
        $row = $this->row(2);
        self::assertSame(1, $row['purchased']);
        self::assertSame('Aunt Sue', $row['purchased_by']);
        self::assertSame('Enjoy!', $row['purchase_message']);
    }

    public function testMissingItemRedirectsOnMarkButFallsThroughOnToggle(): void
    {
        $token = $this->fetchCsrfToken();
        $before = $this->registryRows();
        $mark = ['admin_mark_purchased' => 1, 'csrf_token' => $token];
        $missing = $this->postForm($mark + ['item_id' => 999]);
        self::assertSame(302, $missing['status']);
        self::assertStringContainsString('Location: /admin-registry?marked=999', $missing['headers']);

        $invalid = $this->postForm($mark + ['item_id' => 0]);
        self::assertSame(200, $invalid['status']);
        $toggle = $this->postForm(['toggle_purchased' => 999, 'csrf_token' => $token]);
        self::assertSame(200, $toggle['status']);
        self::assertStringNotContainsString('Item status updated!', $toggle['body']);
        self::assertSame($before, $this->registryRows());
    }

    public function testValidBulkMarkAvailableSucceedsAndPersists(): void
    {
        $token = $this->fetchCsrfToken();

        $response = $this->postForm(self::submissions()['bulk mark available'] + ['csrf_token' => $token]);

        self::assertSame(302, $response['status'], $response['body']);
        self::assertStringContainsString('Location: /admin-registry?unmarked=1#recent-purchases', $response['headers']);
        $row = $this->row(1);
        self::assertSame(0, $row['purchased']);
        self::assertNull($row['purchased_by']);
        self::assertNull($row['purchase_message']);
    }

    public function testBulkRedirectCountsPositiveSubmissionsAndOmitsQueryForEmptySelections(): void
    {
        $fields = ['bulk_mark_available' => 1, 'csrf_token' => $this->fetchCsrfToken()];
        $before = $this->registryRows();
        foreach ([[], ['unmark_ids' => '1'], ['unmark_ids' => [0, -1]]] as $empty) {
            $response = $this->postForm($fields + $empty);
            self::assertSame(302, $response['status']);
            self::assertStringContainsString('Location: /admin-registry#recent-purchases', $response['headers']);
        }
        self::assertSame($before, $this->registryRows());

        $response = $this->postForm($fields + ['unmark_ids' => ['1', '999', '1', '0', '-2']]);
        self::assertSame(302, $response['status']);
        self::assertStringContainsString('Location: /admin-registry?unmarked=3#recent-purchases', $response['headers']);
        self::assertSame(0, $this->row(1)['purchased']);
    }

    public function testValidBulkReorderSucceedsAndPersists(): void
    {
        $token = $this->fetchCsrfToken();

        $response = $this->postForm(self::submissions()['bulk reorder'] + ['csrf_token' => $token]);

        self::assertSame(302, $response['status'], $response['body']);
        self::assertStringContainsString('Location: /admin-registry?reordered=1', $response['headers']);
        self::assertSame(2, $this->row(1)['sort_order']);
        self::assertSame(1, $this->row(2)['sort_order']);
    }

    public function testValidDeleteApiRequestSucceedsAndPersists(): void
    {
        $token = $this->fetchCsrfToken();

        $response = $this->postDeleteApi($token);

        self::assertSame(200, $response['status'], $response['body']);
        $result = json_decode($response['body'], true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($result);
        self::assertSame(true, $result['success']);
        self::assertSame([1], $this->registryItemIds());
    }

    public function testDeleteApiRejectsSubmissionWithoutCsrfToken(): void
    {
        $this->fetchCsrfToken();

        $response = $this->http->request(
            '/api/delete-registry-item',
            'POST',
            (string) json_encode(['item_id' => 2]),
            [
                'X-Test-Authorized: 1',
                'Content-Type: application/json',
                'Origin: ' . $this->http->origin(),
                'Sec-Fetch-Site: same-origin',
            ],
        );

        self::assertSame(403, $response['status'], $response['body']);
        self::assertSame([1, 2], $this->registryItemIds());
    }

    public function testDeleteApiRejectsInvalidOrigin(): void
    {
        $token = $this->fetchCsrfToken();

        $response = $this->http->request(
            '/api/delete-registry-item',
            'POST',
            (string) json_encode(['item_id' => 2]),
            [
                'X-Test-Authorized: 1',
                'Content-Type: application/json',
                'Origin: https://evil.example',
                'X-CSRF-Token: ' . $token,
            ],
        );

        self::assertSame(403, $response['status'], $response['body']);
        self::assertSame([1, 2], $this->registryItemIds());
    }

    public function testDeleteApiRejectsNonJsonContentType(): void
    {
        $token = $this->fetchCsrfToken();

        $response = $this->http->request(
            '/api/delete-registry-item',
            'POST',
            (string) json_encode(['item_id' => 2]),
            [
                'X-Test-Authorized: 1',
                'Content-Type: text/plain',
                'Origin: ' . $this->http->origin(),
                'Sec-Fetch-Site: same-origin',
                'X-CSRF-Token: ' . $token,
            ],
        );

        self::assertSame(415, $response['status'], $response['body']);
        self::assertSame([1, 2], $this->registryItemIds());
    }

    public function testDeleteFetchRendersCsrfTokenHeader(): void
    {
        $page = $this->http->request('/admin-registry', headers: ['X-Test-Authorized: 1']);
        self::assertSame(200, $page['status'], $page['body']);
        $start = strpos($page['body'], "fetch('/api/delete-registry-item.php'");
        self::assertNotFalse($start);
        $snippet = substr($page['body'], $start, 400);
        self::assertStringContainsString("'Content-Type': 'application/json'", $snippet);
        self::assertStringContainsString("'X-CSRF-Token':", $snippet);
    }

    public function testValidTogglePurchasedSucceedsAndPersists(): void
    {
        $token = $this->fetchCsrfToken();

        $response = $this->postForm(self::submissions()['toggle purchased'] + ['csrf_token' => $token]);

        self::assertSame(200, $response['status'], $response['body']);
        self::assertStringContainsString('Item status updated!', $response['body']);
        $row = $this->row(1);
        self::assertSame(0, $row['purchased']);
        self::assertNull($row['purchased_by']);
        self::assertNull($row['purchase_message']);
    }

    public function testValidToggleMostWantedSucceedsAndPersists(): void
    {
        $token = $this->fetchCsrfToken();

        $response = $this->postForm(self::submissions()['toggle most wanted'] + ['csrf_token' => $token]);

        self::assertSame(200, $response['status'], $response['body']);
        self::assertStringContainsString('Most wanted status updated!', $response['body']);
        self::assertSame(1, $this->row(2)['most_wanted']);
    }

    public function testValidToggleLowAlertSucceedsAndPersists(): void
    {
        $token = $this->fetchCsrfToken();
        self::assertNull($this->lowAlertSetting());

        $response = $this->postForm(self::submissions()['toggle low alert'] + ['csrf_token' => $token]);

        self::assertSame(200, $response['status'], $response['body']);
        self::assertStringContainsString('Low-availability email alert is off.', $response['body']);
        self::assertSame('0', $this->lowAlertSetting());

        $response = $this->postForm(self::submissions()['toggle low alert'] + ['csrf_token' => $token]);

        self::assertSame(200, $response['status'], $response['body']);
        self::assertStringContainsString('Low-availability email alert is back on.', $response['body']);
        self::assertSame('1', $this->lowAlertSetting());
    }

    /** @return array<string,array{array<string,mixed>}> */
    public static function moveSubmissions(): array
    {
        return [
            'move up' => [self::submissions()['move up']],
            'move down' => [self::submissions()['move down']],
        ];
    }

    /** @param array<string,mixed> $fields */
    #[DataProvider('moveSubmissions')]
    public function testValidMoveSucceedsAndPersists(array $fields): void
    {
        $token = $this->fetchCsrfToken();

        $response = $this->postForm($fields + ['csrf_token' => $token]);

        self::assertSame(302, $response['status'], $response['body']);
        self::assertStringContainsString('Location: /admin-registry?reordered=1', $response['headers']);
        self::assertSame(2, $this->row(1)['sort_order']);
        self::assertSame(1, $this->row(2)['sort_order']);
    }

    public function testGetOrderingAndAlertActionsChangeNothing(): void
    {
        $this->fetchCsrfToken();
        $before = $this->registryRows();

        foreach (['toggle_low_alert=1', 'move_up=1&id=2', 'move_down=1&id=1'] as $query) {
            $response = $this->http->request(
                '/admin-registry?' . $query,
                headers: ['X-Test-Authorized: 1'],
            );
            self::assertSame(200, $response['status'], $query . ': ' . $response['body']);
            self::assertSame($before, $this->registryRows(), $query);
            self::assertNull($this->lowAlertSetting(), $query);
        }
    }

    public function testGetItemActionsChangeNothing(): void
    {
        $this->fetchCsrfToken();
        $before = $this->registryRows();

        foreach (['delete=2', 'toggle_purchased=1', 'toggle_most_wanted=2'] as $query) {
            $response = $this->http->request(
                '/admin-registry?' . $query,
                headers: ['X-Test-Authorized: 1'],
            );
            self::assertSame(200, $response['status'], $query . ': ' . $response['body']);
            self::assertSame($before, $this->registryRows(), $query);
        }
    }

    public function testMissingOrInvalidCsrfTokenIsRejectedAndChangesNothing(): void
    {
        $this->fetchCsrfToken();
        $before = $this->registryRows();

        foreach (self::submissions() as $label => $fields) {
            foreach ([null, 'wrong-token'] as $badToken) {
                $this->http->clearAcquisitions();
                $submitted = $fields;
                if ($badToken !== null) {
                    $submitted['csrf_token'] = $badToken;
                }
                $response = $this->postForm($submitted, $this->authorizedHeaders(['X-Test-Fail-Db: 1']));
                self::assertSame(403, $response['status'], $label . ': ' . $response['body']);
                self::assertStringContainsString('Invalid CSRF token', $response['body'], $label);
                self::assertFalse($this->http->acquiredDatabase(), $label);
                self::assertSame($before, $this->registryRows(), $label);
                self::assertNull($this->lowAlertSetting(), $label);
            }
        }
    }

    public function testInvalidOriginIsRejectedAndChangesNothing(): void
    {
        $token = $this->fetchCsrfToken();
        $before = $this->registryRows();

        foreach (self::submissions() as $label => $fields) {
            $this->http->clearAcquisitions();
            $response = $this->postForm($fields + ['csrf_token' => $token], [
                'X-Test-Authorized: 1',
                'Content-Type: application/x-www-form-urlencoded',
                'Origin: https://evil.example',
                'X-Test-Fail-Db: 1',
            ]);
            self::assertSame(403, $response['status'], $label . ': ' . $response['body']);
            self::assertStringContainsString('Invalid request origin', $response['body'], $label);
            self::assertFalse($this->http->acquiredDatabase(), $label);
            self::assertSame($before, $this->registryRows(), $label);
            self::assertNull($this->lowAlertSetting(), $label);
        }
    }

    public function testUnverifiedSubmissionWithDeleteQueryChangesNothing(): void
    {
        $this->fetchCsrfToken();
        $before = $this->registryRows();
        $this->http->clearAcquisitions();

        $response = $this->http->request(
            '/admin-registry?delete=2',
            'POST',
            http_build_query([
                'admin_mark_purchased' => '1',
                'item_id' => '2',
                'purchaser_name' => 'Aunt Sue',
                'csrf_token' => 'wrong-token',
            ]),
            $this->authorizedHeaders(),
        );

        self::assertSame(403, $response['status'], $response['body']);
        self::assertSame($before, $this->registryRows(), 'Unverified submission changed registry_items');
        self::assertFalse($this->http->acquiredDatabase(), 'DB reached before CSRF rejection');
    }

    public function testUnverifiedSubmissionWithMoveQueryChangesNothing(): void
    {
        $this->fetchCsrfToken();
        $before = $this->registryRows();
        $this->http->clearAcquisitions();

        $response = $this->http->request(
            '/admin-registry?move_up=1&id=2',
            'POST',
            http_build_query([
                'toggle_low_alert' => '1',
                'csrf_token' => 'wrong-token',
            ]),
            $this->authorizedHeaders(),
        );

        self::assertSame(403, $response['status'], $response['body']);
        self::assertSame($before, $this->registryRows(), 'Unverified submission changed registry_items');
        self::assertNull($this->lowAlertSetting(), 'Unverified submission changed the low alert setting');
        self::assertFalse($this->http->acquiredDatabase(), 'DB reached before CSRF rejection');
    }

    public function testEachRegistryManagerFormRendersTheSessionCsrfToken(): void
    {
        $response = $this->http->request('/admin-registry', headers: ['X-Test-Authorized: 1']);
        self::assertSame(200, $response['status'], $response['body']);
        $xpath = self::xpathFor($response['body']);

        $tokens = [];
        foreach (['item-form', 'admin-purchase-form', 'bulk-unmark-form', 'reorder-form', 'toggle-low-alert-form'] as $formId) {
            $tokens[$formId] = self::hiddenFormInput($xpath, $formId, 'csrf_token')->getAttribute('value');
            self::assertNotSame('', $tokens[$formId], $formId);
        }
        self::assertSame([$tokens['item-form']], array_values(array_unique($tokens)));
    }

    public function testToggleActionsRenderAsVerifiedPostFormsNotLinks(): void
    {
        $response = $this->http->request('/admin-registry', headers: ['X-Test-Authorized: 1']);
        self::assertSame(200, $response['status'], $response['body']);

        self::assertVerifiedPostFormsNotLinks(
            self::xpathFor($response['body']),
            ['toggle_purchased=', 'toggle_most_wanted=', 'delete='],
            [
                'toggle-purchased-recent-form-1' => ['toggle_purchased', '1'],
                'toggle-purchased-form-1' => ['toggle_purchased', '1'],
                'toggle-most-wanted-form-1' => ['toggle_most_wanted', '1'],
                'toggle-most-wanted-form-2' => ['toggle_most_wanted', '2'],
            ],
        );
    }

    public function testOrderingAndAlertActionsRenderAsVerifiedPostFormsNotLinks(): void
    {
        $response = $this->http->request('/admin-registry', headers: ['X-Test-Authorized: 1']);
        self::assertSame(200, $response['status'], $response['body']);
        $xpath = self::xpathFor($response['body']);

        $sessionToken = self::assertVerifiedPostFormsNotLinks(
            $xpath,
            ['toggle_low_alert=', 'move_up=', 'move_down='],
            [
                'move-up-form-1' => ['move_up', '1'],
                'move-up-form-2' => ['move_up', '2'],
                'move-down-form-1' => ['move_down', '1'],
                'move-down-form-2' => ['move_down', '2'],
            ],
        );

        $alertForms = $xpath->query('//form[@id="toggle-low-alert-form"]');
        self::assertNotFalse($alertForms);
        self::assertSame(1, $alertForms->length);
        $alertForm = $alertForms->item(0);
        self::assertInstanceOf(\DOMElement::class, $alertForm);
        self::assertSame('POST', strtoupper($alertForm->getAttribute('method')));
        self::assertSame($sessionToken, self::hiddenFormInput($xpath, 'toggle-low-alert-form', 'csrf_token')->getAttribute('value'));
        self::assertSame('1', self::hiddenFormInput($xpath, 'toggle-low-alert-form', 'toggle_low_alert')->getAttribute('value'));
        $alertButtons = $xpath->query('//form[@id="toggle-low-alert-form"]//button[@type="submit"]');
        self::assertNotFalse($alertButtons);
        self::assertSame(1, $alertButtons->length);
    }

    /**
     * Assert no action links remain and each detached item action form is a
     * POST form carrying the session CSRF token, with one submit button
     * pointing at it. Returns the session token.
     *
     * @param list<string> $actions link query fragments, such as 'move_up='
     * @param array<string,array{string,string}> $expected form id => [field, value]
     */
    private static function assertVerifiedPostFormsNotLinks(\DOMXPath $xpath, array $actions, array $expected): string
    {
        foreach ($actions as $action) {
            $links = $xpath->query('//a[contains(@href, "' . $action . '")]');
            self::assertNotFalse($links, $action);
            self::assertSame(0, $links->length, $action);
        }

        $tokens = [];
        foreach ($expected as $formId => [$field, $value]) {
            $forms = $xpath->query('//form[@id="' . $formId . '"]');
            self::assertNotFalse($forms, $formId);
            self::assertSame(1, $forms->length, $formId);
            $form = $forms->item(0);
            self::assertInstanceOf(\DOMElement::class, $form, $formId);
            self::assertSame('POST', strtoupper($form->getAttribute('method')), $formId);

            $tokens[$formId] = self::hiddenFormInput($xpath, $formId, 'csrf_token')->getAttribute('value');
            self::assertNotSame('', $tokens[$formId], $formId);
            self::assertSame($value, self::hiddenFormInput($xpath, $formId, $field)->getAttribute('value'), $formId);

            $buttons = $xpath->query('//button[@type="submit" and @form="' . $formId . '"]');
            self::assertNotFalse($buttons, $formId);
            self::assertSame(1, $buttons->length, $formId);
        }

        $sessionToken = self::hiddenFormInput($xpath, 'item-form', 'csrf_token')->getAttribute('value');
        self::assertNotSame('', $sessionToken);
        foreach ($tokens as $formId => $formToken) {
            self::assertSame($sessionToken, $formToken, $formId);
        }
        return $sessionToken;
    }

    private function fetchCsrfToken(): string
    {
        $response = $this->http->request('/admin-registry', headers: ['X-Test-Authorized: 1']);
        self::assertSame(200, $response['status'], $response['body']);
        $token = self::hiddenFormInput(self::xpathFor($response['body']), 'item-form', 'csrf_token')->getAttribute('value');
        self::assertNotSame('', $token);
        return $token;
    }

    private static function xpathFor(string $html): \DOMXPath
    {
        $document = new \DOMDocument();
        self::assertTrue($document->loadHTML($html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING));
        return new \DOMXPath($document);
    }

    private static function hiddenFormInput(\DOMXPath $xpath, string $formId, string $name): \DOMElement
    {
        $nodes = $xpath->query('//form[@id="' . $formId . '"]//input[@name="' . $name . '"]');
        self::assertNotFalse($nodes, $formId . ' ' . $name);
        self::assertSame(1, $nodes->length, $formId . ' ' . $name);
        $input = $nodes->item(0);
        self::assertInstanceOf(\DOMElement::class, $input, $formId . ' ' . $name);
        self::assertSame('hidden', $input->getAttribute('type'), $formId . ' ' . $name);
        return $input;
    }

    /**
     * @param array<string,mixed> $fields
     * @param list<string> $headers
     * @return array{status:int,body:string,headers:string}
     */
    private function postForm(array $fields, array $headers = []): array
    {
        return $this->http->request(
            '/admin-registry',
            'POST',
            http_build_query($fields),
            $headers === [] ? $this->authorizedHeaders() : $headers,
        );
    }

    /** @return array{status:int,body:string,headers:string} */
    private function postDeleteApi(string $token): array
    {
        return $this->http->request(
            '/api/delete-registry-item',
            'POST',
            (string) json_encode(['item_id' => 2]),
            [
                'X-Test-Authorized: 1',
                'Content-Type: application/json',
                'Origin: ' . $this->http->origin(),
                'Sec-Fetch-Site: same-origin',
                'X-CSRF-Token: ' . $token,
            ],
        );
    }

    /**
     * @param list<string> $extra
     * @return list<string>
     */
    private function authorizedHeaders(array $extra = []): array
    {
        return array_merge([
            'X-Test-Authorized: 1',
            'Content-Type: application/x-www-form-urlencoded',
            'Origin: ' . $this->http->origin(),
            'Sec-Fetch-Site: same-origin',
        ], $extra);
    }

    /** @return array<string,mixed> */
    private function row(int $id): array
    {
        $query = self::database()->pdo->query("SELECT * FROM registry_items WHERE id = $id");
        self::assertNotFalse($query);
        $row = $query->fetch(PDO::FETCH_ASSOC);
        self::assertIsArray($row);
        return $row;
    }

    /** @return array<string,mixed> */
    private function rowByTitle(string $title): array
    {
        $stmt = self::database()->pdo->prepare('SELECT * FROM registry_items WHERE title = ?');
        $stmt->execute([$title]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        self::assertIsArray($row);
        return $row;
    }

    /** @return list<int> */
    private function registryItemIds(): array
    {
        $query = self::database()->pdo->query('SELECT id FROM registry_items ORDER BY id');
        self::assertNotFalse($query);
        $ids = [];
        foreach ($query->fetchAll(PDO::FETCH_COLUMN) as $id) {
            self::assertIsNumeric($id);
            $ids[] = (int) $id;
        }
        return $ids;
    }

    private function lowAlertSetting(): ?string
    {
        $query = self::database()->pdo->query(
            "SELECT setting_value FROM site_settings WHERE setting_key = 'registry_low_alert_enabled'"
        );
        self::assertNotFalse($query);
        $value = $query->fetchColumn();
        if ($value === false) {
            return null;
        }
        self::assertIsString($value);
        return $value;
    }

    /** @return array<mixed> */
    private function registryRows(): array
    {
        $query = self::database()->pdo->query('SELECT * FROM registry_items ORDER BY id');
        self::assertNotFalse($query);
        return $query->fetchAll(PDO::FETCH_ASSOC);
    }
}
