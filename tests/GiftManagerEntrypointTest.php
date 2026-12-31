<?php

declare(strict_types=1);

namespace Wedding\Tests;

use PDO;
use PHPUnit\Framework\TestCase;
use Wedding\Tests\support\GiftStatusHttp;
use Wedding\Tests\support\LocalMariaDb;

final class GiftManagerEntrypointTest extends TestCase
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

    /** @return array<string,array{string,string}> path => [body, label] */
    private static function endpoints(): array
    {
        return [
            '/api/unmark-registry-purchase' => ['{"item_id":1}', 'unmark'],
            '/api/update-purchaser' => ['{"item_id":1,"purchaser_name":"Aunt Sue"}', 'purchaser'],
            '/api/update-gift-value' => ['{"gift_id":1,"value":200}', 'gift value'],
        ];
    }

    public function testValidJsonRequestsWithCsrfHeaderSucceedAndPersist(): void
    {
        $token = $this->fetchCsrfToken();
        $headers = $this->authorizedJsonHeaders($token);

        $purchaser = $this->http->request(
            '/api/update-purchaser',
            'POST',
            '{"item_id":1,"purchaser_name":"Aunt Sue"}',
            $headers,
        );
        self::assertSame(200, $purchaser['status'], $purchaser['body']);
        self::assertSame(
            ['success' => true, 'purchased_by' => 'Aunt Sue'],
            json_decode($purchaser['body'], true, 512, JSON_THROW_ON_ERROR),
        );
        self::assertSame('Aunt Sue', $this->row('registry_items', 1)['purchased_by']);

        $value = $this->http->request(
            '/api/update-gift-value',
            'POST',
            '{"gift_id":1,"value":200}',
            $headers,
        );
        self::assertSame(200, $value['status'], $value['body']);
        $valueResult = json_decode($value['body'], true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($valueResult);
        self::assertTrue($valueResult['success']);
        self::assertSame('$200.00', $valueResult['value_display']);
        self::assertSame('200.00', $this->row('gifts', 1)['value']);

        $unmark = $this->http->request('/api/unmark-registry-purchase', 'POST', '{"item_id":1}', $headers);
        self::assertSame(200, $unmark['status'], $unmark['body']);
        self::assertSame(
            ['success' => true, 'item_id' => 1, 'purchased' => false],
            json_decode($unmark['body'], true, 512, JSON_THROW_ON_ERROR),
        );
        $item = $this->row('registry_items', 1);
        self::assertSame(0, $item['purchased']);
        self::assertNull($item['purchased_by']);
        self::assertNull($item['purchase_message']);
    }

    public function testPurchaseActionsRejectNonpositiveIdsBeforeConnecting(): void
    {
        $headers = $this->authorizedJsonHeaders($this->fetchCsrfToken(), extra: ['X-Test-Fail-Db: 1']);
        $this->http->clearAcquisitions();
        foreach (['{"item_id":0}', '{"item_id":-1}'] as $body) {
            $this->assertJsonError(400, 'Invalid item_id', $this->http->request(
                '/api/unmark-registry-purchase', 'POST', $body, $headers,
            ));
            $this->assertJsonError(400, 'Item ID is required', $this->http->request(
                '/api/update-purchaser', 'POST', $body, $headers,
            ));
        }
        self::assertFalse($this->http->acquiredDatabase());
    }

    public function testPurchaseActionsDistinguishMissingItemsFromAvailableItems(): void
    {
        $headers = $this->authorizedJsonHeaders($this->fetchCsrfToken());
        foreach (['/api/unmark-registry-purchase', '/api/update-purchaser'] as $path) {
            $this->assertJsonError(404, 'Item not found', $this->http->request(
                $path, 'POST', '{"item_id":999}', $headers,
            ));
        }
        $this->assertJsonError(409, 'Item is not currently marked as purchased', $this->http->request(
            '/api/update-purchaser', 'POST', '{"item_id":2,"purchaser_name":"Sam"}', $headers,
        ));
    }

    public function testBlankCorrectionAndRepeatedUnmarkKeepSuccessBodies(): void
    {
        $headers = $this->authorizedJsonHeaders($this->fetchCsrfToken());
        $edit = $this->http->request('/api/update-purchaser', 'POST', '{"item_id":1,"purchaser_name":" "}', $headers);
        self::assertSame(200, $edit['status']);
        self::assertSame(
            ['success' => true, 'purchased_by' => ''],
            json_decode($edit['body'], true, 512, JSON_THROW_ON_ERROR),
        );
        self::assertNull($this->row('registry_items', 1)['purchased_by']);

        for ($attempt = 0; $attempt < 2; $attempt++) {
            $response = $this->http->request('/api/unmark-registry-purchase', 'POST', '{"item_id":1}', $headers);
            self::assertSame(200, $response['status']);
            self::assertSame(
                ['success' => true, 'item_id' => 1, 'purchased' => false],
                json_decode($response['body'], true, 512, JSON_THROW_ON_ERROR),
            );
        }
    }

    public function testPurchaseActionsKeepDatabaseErrorResponses(): void
    {
        $headers = $this->authorizedJsonHeaders($this->fetchCsrfToken(), extra: ['X-Test-Fail-Db: 1']);
        foreach (['/api/unmark-registry-purchase', '/api/update-purchaser'] as $path) {
            $this->assertJsonError(500, 'Database error', $this->http->request(
                $path, 'POST', '{"item_id":1}', $headers,
            ));
            self::assertStringContainsString(basename($path) . ' error: owned connection failure', $this->http->log());
        }
    }

    public function testJsonContentTypeWithCharsetAndBodyTokenAreAccepted(): void
    {
        $token = $this->fetchCsrfToken();

        $charset = $this->http->request(
            '/api/update-gift-value',
            'POST',
            '{"gift_id":1,"value":75}',
            $this->authorizedJsonHeaders($token, contentType: 'application/json; charset=utf-8'),
        );
        self::assertSame(200, $charset['status'], $charset['body']);
        self::assertSame('75.00', $this->row('gifts', 1)['value']);

        $bodyToken = $this->http->request(
            '/api/update-purchaser',
            'POST',
            json_encode(['item_id' => 1, 'purchaser_name' => 'Uncle Bob', 'csrf_token' => $token], JSON_THROW_ON_ERROR),
            $this->authorizedJsonHeaders(),
        );
        self::assertSame(200, $bodyToken['status'], $bodyToken['body']);
        self::assertSame('Uncle Bob', $this->row('registry_items', 1)['purchased_by']);
    }

    public function testMissingOrInvalidCsrfTokenIsRejectedBeforeDatabaseAcquisition(): void
    {
        $token = $this->fetchCsrfToken();
        $this->http->clearAcquisitions();

        foreach (self::endpoints() as $path => [$body, $label]) {
            foreach ([null, 'wrong-token'] as $badToken) {
                $response = $this->http->request(
                    $path,
                    'POST',
                    $body,
                    $this->authorizedJsonHeaders($badToken, extra: ['X-Test-Fail-Db: 1']),
                );
                $this->assertJsonError(403, 'Invalid CSRF token', $response);
                self::assertFalse($this->http->acquiredDatabase(), $label);
            }
        }

        // An explicit empty X-CSRF-Token header overrides a valid body token.
        $emptyHeader = $this->http->request(
            '/api/update-purchaser',
            'POST',
            json_encode(['item_id' => 1, 'purchaser_name' => 'Nope', 'csrf_token' => $token], JSON_THROW_ON_ERROR),
            $this->authorizedJsonHeaders(extra: ['X-CSRF-Token;', 'X-Test-Fail-Db: 1']),
        );
        $this->assertJsonError(403, 'Invalid CSRF token', $emptyHeader);
        self::assertFalse($this->http->acquiredDatabase());
        self::assertSame('Registry guest', $this->row('registry_items', 1)['purchased_by']);
        self::assertSame(1, $this->row('registry_items', 1)['purchased']);
        self::assertSame('50.00', $this->row('gifts', 1)['value']);
    }

    public function testInvalidOriginIsRejectedBeforeDatabaseAcquisition(): void
    {
        $token = $this->fetchCsrfToken();
        $this->http->clearAcquisitions();

        foreach (self::endpoints() as $path => [$body, $label]) {
            $evilOrigin = $this->http->request($path, 'POST', $body, [
                'X-Test-Authorized: 1',
                'Content-Type: application/json',
                'X-CSRF-Token: ' . $token,
                'Origin: https://evil.example',
                'X-Test-Fail-Db: 1',
            ]);
            $this->assertJsonError(403, 'Invalid request origin', $evilOrigin);

            $noSignals = $this->http->request($path, 'POST', $body, [
                'X-Test-Authorized: 1',
                'Content-Type: application/json',
                'X-CSRF-Token: ' . $token,
                'X-Test-Fail-Db: 1',
            ]);
            $this->assertJsonError(403, 'Invalid request origin', $noSignals);
            self::assertFalse($this->http->acquiredDatabase(), $label);
        }
        self::assertSame(1, $this->row('registry_items', 1)['purchased']);
    }

    public function testNonJsonContentTypeIsRejectedBeforeDatabaseAcquisition(): void
    {
        $token = $this->fetchCsrfToken();
        $this->http->clearAcquisitions();

        foreach (self::endpoints() as $path => [$body, $label]) {
            foreach (['application/x-www-form-urlencoded', 'text/plain'] as $contentType) {
                $response = $this->http->request(
                    $path,
                    'POST',
                    $body,
                    $this->authorizedJsonHeaders($token, contentType: $contentType, extra: ['X-Test-Fail-Db: 1']),
                );
                $this->assertJsonError(415, 'Content-Type must be application/json', $response);
                self::assertFalse($this->http->acquiredDatabase(), $label . ' ' . $contentType);
            }
        }
        self::assertSame(1, $this->row('registry_items', 1)['purchased']);
        self::assertSame('Registry guest', $this->row('registry_items', 1)['purchased_by']);
        self::assertSame('50.00', $this->row('gifts', 1)['value']);
    }

    public function testJsonContentTypeIsCaseInsensitiveAndMissingContentTypeIsRejected(): void
    {
        $token = $this->fetchCsrfToken();

        $upper = $this->http->request(
            '/api/update-gift-value',
            'POST',
            '{"gift_id":1,"value":60}',
            $this->authorizedJsonHeaders($token, contentType: 'Application/JSON'),
        );
        self::assertSame(200, $upper['status'], $upper['body']);
        self::assertSame('60.00', $this->row('gifts', 1)['value']);

        $this->http->clearAcquisitions();
        // "Content-Type;" asks cURL to send an empty Content-Type instead of
        // its application/x-www-form-urlencoded default for string bodies.
        $missing = $this->http->request(
            '/api/update-gift-value',
            'POST',
            '{"gift_id":1,"value":61}',
            [
                'X-Test-Authorized: 1',
                'Content-Type;',
                'Origin: ' . $this->http->origin(),
                'Sec-Fetch-Site: same-origin',
                'X-CSRF-Token: ' . $token,
                'X-Test-Fail-Db: 1',
            ],
        );
        $this->assertJsonError(415, 'Content-Type must be application/json', $missing);
        self::assertFalse($this->http->acquiredDatabase());
        self::assertSame('60.00', $this->row('gifts', 1)['value']);
    }

    public function testMalformedJsonBodiesKeepBadRequestErrorsAfterValidToken(): void
    {
        $token = $this->fetchCsrfToken();
        $this->http->clearAcquisitions();
        $headers = $this->authorizedJsonHeaders($token, extra: ['X-Test-Fail-Db: 1']);

        $this->assertJsonError(400, 'Invalid item_id', $this->http->request(
            '/api/unmark-registry-purchase',
            'POST',
            '{broken',
            $headers,
        ));
        $this->assertJsonError(400, 'Item ID is required', $this->http->request(
            '/api/update-purchaser',
            'POST',
            '"scalar"',
            $headers,
        ));
        $this->assertJsonError(400, 'Invalid gift_id', $this->http->request(
            '/api/update-gift-value',
            'POST',
            '[]',
            $headers,
        ));
        self::assertFalse($this->http->acquiredDatabase());
    }

    public function testMethodAndAuthorizationKeepPrecedenceOverNewChecks(): void
    {
        foreach (self::endpoints() as $path => [$body]) {
            $this->assertJsonError(405, 'Method not allowed', $this->http->request($path));
            $this->assertJsonError(401, 'Admin authentication required', $this->http->request(
                $path,
                'POST',
                $body,
                ['Content-Type: text/plain', 'X-Test-Fail-Db: 1'],
            ));
            self::assertFalse($this->http->acquiredDatabase(), $path);
        }
    }

    public function testAdminPagesRenderCsrfTokenHeaderInEachGiftManagerFetch(): void
    {
        $page = $this->http->request('/admin-gifts', headers: ['X-Test-Authorized: 1']);
        self::assertSame(200, $page['status']);
        foreach (['/api/unmark-registry-purchase.php', '/api/update-purchaser.php', '/api/update-gift-value.php'] as $url) {
            $start = strpos($page['body'], "fetch('" . $url . "'");
            self::assertNotFalse($start, $url);
            $snippet = substr($page['body'], $start, 400);
            self::assertStringContainsString("'Content-Type': 'application/json'", $snippet, $url);
            self::assertStringContainsString("'X-CSRF-Token':", $snippet, $url);
        }

        // The registry manager reuses update-purchaser for its inline edit.
        $registryPage = $this->http->request('/admin-registry', headers: ['X-Test-Authorized: 1']);
        self::assertSame(200, $registryPage['status'], $registryPage['body']);
        $start = strpos($registryPage['body'], "fetch('/api/update-purchaser.php'");
        self::assertNotFalse($start);
        $snippet = substr($registryPage['body'], $start, 400);
        self::assertStringContainsString("'Content-Type': 'application/json'", $snippet);
        self::assertStringContainsString("'X-CSRF-Token':", $snippet);
    }

    /**
     * Delete, add, update and saving a note. Add and update share the
     * description handler.
     *
     * @return array<string,array<string,string>>
     */
    private static function giftSubmissions(): array
    {
        return [
            'gift delete' => [
                'delete' => '1',
            ],
            'gift add' => [
                'description' => 'Crystal bowl',
                'purchaser_name' => 'Aunt Mae',
                'notes' => 'Blue ribbon',
                'received_on' => '2024-05-06',
                'value' => '80.00',
            ],
            'gift update' => [
                'gift_id' => '1',
                'description' => 'Cut-glass vase',
                'purchaser_name' => 'Manual guest',
                'notes' => 'Keep this note',
                'received_on' => '2022-03-04',
                'value' => '75.00',
            ],
            'save note' => [
                'save_registry_note' => '1',
                'registry_item_id' => '1',
                'admin_note' => 'Bring the kettle box.',
            ],
        ];
    }

    public function testGetOfOldDeleteLinkChangesNothing(): void
    {
        $this->fetchCsrfToken();
        $beforeGifts = $this->tableRows('gifts');
        $beforeRegistry = $this->tableRows('registry_items');

        $response = $this->http->request('/admin-gifts?delete=1', headers: ['X-Test-Authorized: 1']);

        self::assertSame(200, $response['status'], $response['body']);
        self::assertStringNotContainsString('Location:', $response['headers']);
        self::assertSame($beforeGifts, $this->tableRows('gifts'));
        self::assertSame($beforeRegistry, $this->tableRows('registry_items'));
        self::assertSame('A vase', $this->row('gifts', 1)['description']);
    }

    public function testMissingOrInvalidCsrfTokenIsRejectedAndGiftActionsChangeNothing(): void
    {
        $this->fetchCsrfToken();
        $beforeGifts = $this->tableRows('gifts');
        $beforeRegistry = $this->tableRows('registry_items');

        foreach (self::giftSubmissions() as $label => $fields) {
            foreach ([null, 'wrong-token'] as $badToken) {
                $this->http->clearAcquisitions();
                $submitted = $fields;
                if ($badToken !== null) {
                    $submitted['csrf_token'] = $badToken;
                }
                $response = $this->postGiftForm($submitted, $this->authorizedFormHeaders(['X-Test-Fail-Db: 1']));
                self::assertSame(403, $response['status'], $label . ': ' . $response['body']);
                self::assertStringContainsString('Invalid CSRF token', $response['body'], $label);
                self::assertStringContainsString('Return to Gift Manager', $response['body'], $label);
                self::assertStringContainsString('/admin-gifts#gifts-table', $response['body'], $label);
                self::assertFalse($this->http->acquiredDatabase(), $label);
                self::assertSame($beforeGifts, $this->tableRows('gifts'), $label);
                self::assertSame($beforeRegistry, $this->tableRows('registry_items'), $label);
            }
        }
    }

    public function testInvalidOriginIsRejectedAndGiftActionsChangeNothing(): void
    {
        $token = $this->fetchCsrfToken();
        $beforeGifts = $this->tableRows('gifts');
        $beforeRegistry = $this->tableRows('registry_items');

        foreach (self::giftSubmissions() as $label => $fields) {
            $this->http->clearAcquisitions();
            $response = $this->postGiftForm($fields + ['csrf_token' => $token], [
                'X-Test-Authorized: 1',
                'Content-Type: application/x-www-form-urlencoded',
                'Origin: https://evil.example',
                'X-Test-Fail-Db: 1',
            ]);
            self::assertSame(403, $response['status'], $label . ': ' . $response['body']);
            self::assertStringContainsString('Invalid request origin', $response['body'], $label);
            self::assertFalse($this->http->acquiredDatabase(), $label);
            self::assertSame($beforeGifts, $this->tableRows('gifts'), $label);
            self::assertSame($beforeRegistry, $this->tableRows('registry_items'), $label);
        }
    }

    public function testUnverifiedSubmissionWithDeleteQueryChangesNothing(): void
    {
        $this->fetchCsrfToken();
        $beforeGifts = $this->tableRows('gifts');
        $beforeRegistry = $this->tableRows('registry_items');
        $this->http->clearAcquisitions();

        $response = $this->http->request(
            '/admin-gifts?delete=1',
            'POST',
            http_build_query([
                'save_registry_note' => '1',
                'registry_item_id' => '1',
                'admin_note' => 'Forged note',
                'csrf_token' => 'wrong-token',
            ]),
            $this->authorizedFormHeaders(),
        );

        self::assertSame(403, $response['status'], $response['body']);
        self::assertStringContainsString('Invalid CSRF token', $response['body']);
        self::assertSame($beforeGifts, $this->tableRows('gifts'), 'Unverified submission changed gifts');
        self::assertSame($beforeRegistry, $this->tableRows('registry_items'), 'Unverified submission changed registry_items');
        self::assertFalse($this->http->acquiredDatabase(), 'DB reached before CSRF rejection');
    }

    public function testValidGiftDeleteSucceedsAndPersists(): void
    {
        $response = $this->submitRenderedForm('/admin-gifts', 'delete-gift-form-1', self::giftSubmissions()['gift delete']);

        self::assertSame(302, $response['status'], $response['body']);
        self::assertStringContainsString('Location: /admin-gifts?deleted=1#gifts-table', $response['headers']);
        self::assertFalse($this->giftExists(1));
        self::assertSame('Cash', $this->row('gifts', 2)['description']);
    }

    public function testValidGiftAddSucceedsAndPersists(): void
    {
        $response = $this->submitRenderedForm('/admin-gifts', 'gift-form', self::giftSubmissions()['gift add']);

        self::assertSame(302, $response['status'], $response['body']);
        self::assertStringContainsString('Location: /admin-gifts?added=1#gifts-table', $response['headers']);
        $row = $this->giftByDescription('Crystal bowl');
        self::assertSame('Aunt Mae', $row['purchaser_name']);
        self::assertSame('Blue ribbon', $row['notes']);
        self::assertSame('2024-05-06', $row['received_on']);
        self::assertSame('80.00', $row['value']);
        self::assertSame(0, $row['is_cash']);
    }

    public function testValidGiftUpdateSucceedsAndPersists(): void
    {
        $response = $this->submitRenderedForm('/admin-gifts?edit=1', 'gift-form', self::giftSubmissions()['gift update']);

        self::assertSame(302, $response['status'], $response['body']);
        self::assertStringContainsString('Location: /admin-gifts?updated=1#gifts-table', $response['headers']);
        $row = $this->row('gifts', 1);
        self::assertSame('Cut-glass vase', $row['description']);
        self::assertSame('Manual guest', $row['purchaser_name']);
        self::assertSame('75.00', $row['value']);
        self::assertSame('Keep this note', $row['notes']);
    }

    public function testValidSaveNoteSucceedsAndPersists(): void
    {
        $response = $this->submitRenderedForm('/admin-gifts', 'registry-note-form', self::giftSubmissions()['save note']);

        self::assertSame(302, $response['status'], $response['body']);
        self::assertStringContainsString('Location: /admin-gifts?note_saved=1#gifts-table', $response['headers']);
        $saved = $this->row('registry_items', 1);
        self::assertSame('Bring the kettle box.', $saved['admin_note']);
        $updatedAt = $saved['updated_at'];
        self::assertIsString($updatedAt);
        self::assertSame('2021-02-03', substr($updatedAt, 0, 10));
    }

    public function testGiftActionsRenderAsVerifiedPostForms(): void
    {
        $response = $this->http->request('/admin-gifts', headers: ['X-Test-Authorized: 1']);
        self::assertSame(200, $response['status'], $response['body']);
        $xpath = self::xpathFor($response['body']);

        $deleteLinks = $xpath->query('//a[contains(@href, "delete=")]');
        self::assertNotFalse($deleteLinks);
        self::assertSame(0, $deleteLinks->length);

        $tokens = [
            'gift-form' => self::hiddenFormInput($xpath, 'gift-form', 'csrf_token')->getAttribute('value'),
            'registry-note-form' => self::hiddenFormInput($xpath, 'registry-note-form', 'csrf_token')->getAttribute('value'),
        ];
        foreach ([1, 2] as $giftId) {
            $formId = 'delete-gift-form-' . $giftId;
            $tokens[$formId] = self::hiddenFormInput($xpath, $formId, 'csrf_token')->getAttribute('value');
            self::assertSame((string) $giftId, self::hiddenFormInput($xpath, $formId, 'delete')->getAttribute('value'));
            $form = self::formElement($xpath, $formId);
            self::assertSame('POST', strtoupper($form->getAttribute('method')));
            self::assertSame('/admin-gifts#gifts-table', $form->getAttribute('action'));
            $button = $xpath->query('//form[@id="' . $formId . '"]//button[@type="submit"]');
            self::assertNotFalse($button);
            self::assertSame(1, $button->length);
            $submit = $button->item(0);
            self::assertInstanceOf(\DOMElement::class, $submit);
            self::assertSame('Delete', trim($submit->textContent));
        }
        self::assertNotSame('', $tokens['gift-form']);
        foreach ($tokens as $formId => $formToken) {
            self::assertSame($tokens['gift-form'], $formToken, $formId);
        }
        self::assertSame('1', self::hiddenFormInput($xpath, 'registry-note-form', 'save_registry_note')->getAttribute('value'));
    }

    private function fetchCsrfToken(): string
    {
        $response = $this->http->request('/admin-gifts', headers: ['X-Test-Authorized: 1']);
        self::assertSame(200, $response['status']);
        $document = new \DOMDocument();
        self::assertTrue($document->loadHTML($response['body'], LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING));
        $xpath = new \DOMXPath($document);
        $nodes = $xpath->query('//form[contains(@class,"toggle-status-form")]//input[@name="csrf_token"]');
        self::assertNotFalse($nodes);
        self::assertGreaterThan(0, $nodes->length);
        $input = $nodes->item(0);
        self::assertInstanceOf(\DOMElement::class, $input);
        $token = $input->getAttribute('value');
        self::assertNotSame('', $token);
        return $token;
    }

    /**
     * @param list<string> $extra
     * @return list<string>
     */
    private function authorizedJsonHeaders(
        ?string $token = null,
        string $contentType = 'application/json',
        array $extra = [],
    ): array {
        $headers = [
            'X-Test-Authorized: 1',
            'Content-Type: ' . $contentType,
            'Origin: ' . $this->http->origin(),
            'Sec-Fetch-Site: same-origin',
        ];
        if ($token !== null) {
            $headers[] = 'X-CSRF-Token: ' . $token;
        }
        return array_merge($headers, $extra);
    }

    private static function xpathFor(string $html): \DOMXPath
    {
        $document = new \DOMDocument();
        self::assertTrue($document->loadHTML($html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING));
        return new \DOMXPath($document);
    }

    private static function formElement(\DOMXPath $xpath, string $formId): \DOMElement
    {
        $forms = $xpath->query('//form[@id="' . $formId . '"]');
        self::assertNotFalse($forms, $formId);
        self::assertSame(1, $forms->length, $formId);
        $form = $forms->item(0);
        self::assertInstanceOf(\DOMElement::class, $form, $formId);
        return $form;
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
     * @param array<string,string> $values
     * @return array{status:int,body:string,headers:string}
     */
    private function submitRenderedForm(string $page, string $formId, array $values): array
    {
        $response = $this->http->request($page, headers: ['X-Test-Authorized: 1']);
        self::assertSame(200, $response['status']);
        $xpath = self::xpathFor($response['body']);
        $form = self::formElement($xpath, $formId);
        self::assertSame('POST', strtoupper($form->getAttribute('method')));
        $action = $form->getAttribute('action');
        self::assertSame('/admin-gifts', parse_url($action, PHP_URL_PATH));
        $token = self::hiddenFormInput($xpath, $formId, 'csrf_token')->getAttribute('value');
        self::assertNotSame('', $token);
        $submission = ['csrf_token' => $token];
        foreach ($values as $name => $value) {
            $controls = $xpath->query(".//*[self::input or self::textarea][@name='$name' and not(@disabled) and not(@readonly)]", $form);
            self::assertNotFalse($controls);
            self::assertCount(1, $controls, "Expected a Gift form control for $name.");
            $control = $controls->item(0);
            self::assertInstanceOf(\DOMElement::class, $control);
            if ($control->getAttribute('type') === 'hidden' && $name !== 'registry_item_id') {
                self::assertSame($value, $control->getAttribute('value'), $name);
            }
            $submission[$control->getAttribute('name')] = $value;
        }

        return $this->http->request($action, 'POST', http_build_query($submission), $this->authorizedFormHeaders());
    }

    /**
     * @param array<string,string> $fields
     * @param list<string> $headers
     * @return array{status:int,body:string,headers:string}
     */
    private function postGiftForm(array $fields, array $headers = []): array
    {
        return $this->http->request(
            '/admin-gifts',
            'POST',
            http_build_query($fields),
            $headers === [] ? $this->authorizedFormHeaders() : $headers,
        );
    }

    /**
     * @param list<string> $extra
     * @return list<string>
     */
    private function authorizedFormHeaders(array $extra = []): array
    {
        return array_merge([
            'X-Test-Authorized: 1',
            'Content-Type: application/x-www-form-urlencoded',
            'Origin: ' . $this->http->origin(),
            'Sec-Fetch-Site: same-origin',
        ], $extra);
    }

    /** @return array<mixed> */
    private function tableRows(string $table): array
    {
        $query = self::database()->pdo->query('SELECT * FROM ' . $table . ' ORDER BY id');
        self::assertNotFalse($query);
        return $query->fetchAll(PDO::FETCH_ASSOC);
    }

    private function giftExists(int $id): bool
    {
        $statement = self::database()->pdo->prepare('SELECT id FROM gifts WHERE id = ?');
        $statement->execute([$id]);
        return $statement->fetch(PDO::FETCH_ASSOC) !== false;
    }

    /** @return array<string,mixed> */
    private function giftByDescription(string $description): array
    {
        $statement = self::database()->pdo->prepare('SELECT * FROM gifts WHERE description = ?');
        $statement->execute([$description]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        self::assertIsArray($row);
        return $row;
    }

    /** @return array<string,mixed> */
    private function row(string $table, int $id): array
    {
        $query = self::database()->pdo->query("SELECT * FROM $table WHERE id = $id");
        self::assertNotFalse($query);
        $row = $query->fetch(PDO::FETCH_ASSOC);
        self::assertIsArray($row);
        return $row;
    }

    /** @param array{status:int,body:string,headers:string} $response */
    private function assertJsonError(int $status, string $message, array $response): void
    {
        self::assertSame($status, $response['status'], $response['body']);
        self::assertSame(
            ['success' => false, 'error' => $message],
            json_decode($response['body'], true, 512, JSON_THROW_ON_ERROR),
        );
    }
}
