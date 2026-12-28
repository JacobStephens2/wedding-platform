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
