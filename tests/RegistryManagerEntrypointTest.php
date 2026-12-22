<?php

declare(strict_types=1);

namespace Wedding\Tests;

use PDO;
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

    /**
     * Eight submissions covering the seven Registry manager POST handlers,
     * keyed by label. Item add and item edit share the single `title` handler.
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
            'item delete' => [
                'delete' => '2',
            ],
            'toggle purchased' => [
                'toggle_purchased' => '1',
            ],
            'toggle most wanted' => [
                'toggle_most_wanted' => '2',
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

    public function testValidBulkReorderSucceedsAndPersists(): void
    {
        $token = $this->fetchCsrfToken();

        $response = $this->postForm(self::submissions()['bulk reorder'] + ['csrf_token' => $token]);

        self::assertSame(302, $response['status'], $response['body']);
        self::assertStringContainsString('Location: /admin-registry?reordered=1', $response['headers']);
        self::assertSame(2, $this->row(1)['sort_order']);
        self::assertSame(1, $this->row(2)['sort_order']);
    }

    public function testValidItemDeleteSucceedsAndPersists(): void
    {
        $token = $this->fetchCsrfToken();

        $response = $this->postForm(self::submissions()['item delete'] + ['csrf_token' => $token]);

        self::assertSame(200, $response['status'], $response['body']);
        self::assertStringContainsString('Registry item deleted successfully!', $response['body']);
        self::assertSame([1], $this->registryItemIds());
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

    public function testEachRegistryManagerFormRendersTheSessionCsrfToken(): void
    {
        $response = $this->http->request('/admin-registry', headers: ['X-Test-Authorized: 1']);
        self::assertSame(200, $response['status'], $response['body']);
        $document = new \DOMDocument();
        self::assertTrue($document->loadHTML($response['body'], LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING));
        $xpath = new \DOMXPath($document);

        $tokens = [];
        foreach (['item-form', 'admin-purchase-form', 'bulk-unmark-form', 'reorder-form'] as $formId) {
            $nodes = $xpath->query('//form[@id="' . $formId . '"]//input[@name="csrf_token"]');
            self::assertNotFalse($nodes, $formId);
            self::assertSame(1, $nodes->length, $formId);
            $input = $nodes->item(0);
            self::assertInstanceOf(\DOMElement::class, $input, $formId);
            self::assertSame('hidden', $input->getAttribute('type'), $formId);
            $tokens[$formId] = $input->getAttribute('value');
            self::assertNotSame('', $tokens[$formId], $formId);
        }
        self::assertSame([$tokens['item-form']], array_values(array_unique($tokens)));
    }

    public function testItemActionsRenderAsVerifiedPostFormsNotLinks(): void
    {
        $response = $this->http->request('/admin-registry', headers: ['X-Test-Authorized: 1']);
        self::assertSame(200, $response['status'], $response['body']);
        $document = new \DOMDocument();
        self::assertTrue($document->loadHTML($response['body'], LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING));
        $xpath = new \DOMXPath($document);

        foreach (['toggle_purchased=', 'toggle_most_wanted=', 'delete='] as $action) {
            $links = $xpath->query('//a[contains(@href, "' . $action . '")]');
            self::assertNotFalse($links, $action);
            self::assertSame(0, $links->length, $action);
        }

        $expected = [
            'toggle-purchased-recent-form-1' => ['toggle_purchased', '1'],
            'toggle-purchased-form-1' => ['toggle_purchased', '1'],
            'toggle-most-wanted-form-1' => ['toggle_most_wanted', '1'],
            'toggle-most-wanted-form-2' => ['toggle_most_wanted', '2'],
        ];
        $tokens = [];
        foreach ($expected as $formId => [$field, $value]) {
            $forms = $xpath->query('//form[@id="' . $formId . '"]');
            self::assertNotFalse($forms, $formId);
            self::assertSame(1, $forms->length, $formId);
            $form = $forms->item(0);
            self::assertInstanceOf(\DOMElement::class, $form, $formId);
            self::assertSame('POST', strtoupper($form->getAttribute('method')), $formId);

            $tokenInputs = $xpath->query('//form[@id="' . $formId . '"]//input[@name="csrf_token"]');
            self::assertNotFalse($tokenInputs, $formId);
            self::assertSame(1, $tokenInputs->length, $formId);
            $tokenInput = $tokenInputs->item(0);
            self::assertInstanceOf(\DOMElement::class, $tokenInput, $formId);
            self::assertSame('hidden', $tokenInput->getAttribute('type'), $formId);
            $tokens[$formId] = $tokenInput->getAttribute('value');
            self::assertNotSame('', $tokens[$formId], $formId);

            $fieldInputs = $xpath->query('//form[@id="' . $formId . '"]//input[@name="' . $field . '"]');
            self::assertNotFalse($fieldInputs, $formId);
            self::assertSame(1, $fieldInputs->length, $formId);
            $fieldInput = $fieldInputs->item(0);
            self::assertInstanceOf(\DOMElement::class, $fieldInput, $formId);
            self::assertSame('hidden', $fieldInput->getAttribute('type'), $formId);
            self::assertSame($value, $fieldInput->getAttribute('value'), $formId);

            $buttons = $xpath->query('//button[@type="submit" and @form="' . $formId . '"]');
            self::assertNotFalse($buttons, $formId);
            self::assertSame(1, $buttons->length, $formId);
        }
        self::assertSame([reset($tokens)], array_values(array_unique($tokens)));
    }

    private function fetchCsrfToken(): string
    {
        $response = $this->http->request('/admin-registry', headers: ['X-Test-Authorized: 1']);
        self::assertSame(200, $response['status'], $response['body']);
        $document = new \DOMDocument();
        self::assertTrue($document->loadHTML($response['body'], LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING));
        $xpath = new \DOMXPath($document);
        $nodes = $xpath->query('//form[@id="item-form"]//input[@name="csrf_token"]');
        self::assertNotFalse($nodes);
        self::assertGreaterThan(0, $nodes->length);
        $input = $nodes->item(0);
        self::assertInstanceOf(\DOMElement::class, $input);
        $token = $input->getAttribute('value');
        self::assertNotSame('', $token);
        return $token;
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

    /** @return array<mixed> */
    private function registryRows(): array
    {
        $query = self::database()->pdo->query('SELECT * FROM registry_items ORDER BY id');
        self::assertNotFalse($query);
        return $query->fetchAll(PDO::FETCH_ASSOC);
    }
}
