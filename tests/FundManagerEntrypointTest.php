<?php

declare(strict_types=1);

namespace Wedding\Tests;

use DOMDocument;
use DOMElement;
use DOMXPath;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Wedding\Tests\support\GiftStatusHttp;
use Wedding\Tests\support\LocalMariaDb;

final class FundManagerEntrypointTest extends TestCase
{
    private static LocalMariaDb $database;
    private GiftStatusHttp $http;

    public static function setUpBeforeClass(): void
    {
        self::$database = new LocalMariaDb();
    }

    public static function tearDownAfterClass(): void
    {
        self::$database->close();
    }

    protected function setUp(): void
    {
        self::$database->reset();
        $this->http = new GiftStatusHttp(self::$database);
    }

    protected function tearDown(): void
    {
        if (isset($this->http)) {
            $this->http->close();
        }
    }

    /** @return array<string,array{string,string}> */
    public static function oldActionLinks(): array
    {
        return [
            'house delete' => ['/admin-house-fund?delete=1', 'House guest'],
            'house visibility' => ['/admin-house-fund?toggle_visibility=1', 'Visible on registry page'],
            'honeymoon delete' => ['/admin-honeymoon-fund?delete=1', 'Honeymoon guest'],
            'honeymoon visibility' => ['/admin-honeymoon-fund?toggle_visibility=1', 'Visible on registry page'],
        ];
    }

    #[DataProvider('oldActionLinks')]
    public function testOldGetActionDoesNotChangeFund(string $path, string $unchangedText): void
    {
        $response = $this->http->request($path, headers: ['X-Test-Authorized: 1']);

        self::assertSame(200, $response['status']);
        self::assertTrue(str_contains($response['body'], $unchangedText), 'Expected unchanged state: ' . $unchangedText);
    }

    /** @return iterable<string,array{string,array<string,string>}> */
    public static function submissions(): iterable
    {
        $actions = [
            'add' => ['amount' => '25.50', 'contributor_name' => 'Faux contributor'],
            'edit' => ['contribution_id' => '1', 'amount' => '25.50', 'contributor_name' => 'Faux contributor'],
            'delete' => ['delete' => '1'],
            'visibility' => ['toggle_visibility' => '1'],
        ];
        foreach (self::funds() as $fund => [$path]) {
            foreach ($actions as $action => $fields) {
                yield "$fund $action" => [$path, $fields];
            }
        }
    }

    /** @param array<string,string> $fields */
    #[DataProvider('submissions')]
    public function testUnverifiedPostIsRejectedBeforeDatabase(string $path, array $fields): void
    {
        foreach ([[], ['csrf_token' => 'wrong-token']] as $token) {
            $response = $this->post($path, $fields + $token, $this->http->origin());

            self::assertSame(403, $response['status'], 'A submission without a valid token must be rejected');
            self::assertStringContainsString('Invalid CSRF token', $response['body']);
            self::assertStringContainsString('href="' . $path . '"', $response['body']);
            self::assertFalse($this->http->acquiredDatabase());
        }
    }

    /** @param array<string,string> $fields */
    #[DataProvider('submissions')]
    public function testPostWithoutOriginMetadataIsRejectedWithAValidToken(string $path, array $fields): void
    {
        $before = $this->get($path);
        $token = self::element($before, '//input[@type="hidden" and @name="csrf_token"]')->getAttribute('value');
        self::assertNotSame('', $token);
        $this->http->clearAcquisitions();

        $response = $this->post($path, $fields + ['csrf_token' => $token]);

        self::assertSame(403, $response['status']);
        self::assertStringContainsString('Invalid request origin', $response['body']);
        self::assertFalse($this->http->acquiredDatabase());
    }

    /** @return array<string,array{string,string}> */
    public static function funds(): array
    {
        return [
            'house' => ['/admin-house-fund', 'House guest'],
            'honeymoon' => ['/admin-honeymoon-fund', 'Honeymoon guest'],
        ];
    }

    #[DataProvider('funds')]
    public function testVerifiedFormsPersistFundChanges(string $path, string $seededGuest): void
    {
        $page = $this->get($path);
        self::assertStringContainsString($seededGuest, $page);

        $this->submit($page, 'Hide from Registry', $path);
        $page = $this->get($path);
        self::assertStringContainsString('Hidden from registry page', $page);

        $this->submit($page, 'Show on Registry', $path);
        $page = $this->get($path);
        self::assertStringContainsString('Visible on registry page', $page);

        self::assertStringContainsString('Are you sure you want to delete this contribution?', $page);
        $this->submit($page, 'Delete', $path);
        $page = $this->get($path);
        self::assertStringNotContainsString($seededGuest, $page);

        $this->submit($page, 'Add Contribution', $path, ['amount' => '25.50', 'contributor_name' => 'Faux contributor']);
        $page = $this->get($path);
        self::assertStringContainsString('Faux contributor', $page);
        self::assertStringContainsString('$25.50', $page);

        $edit = self::element($page, '//a[normalize-space(.)="Edit"]')->getAttribute('href');
        $this->submit($this->get($edit), 'Update Contribution', $path, ['amount' => '30.75', 'contributor_name' => 'Edited contributor']);
        $page = $this->get($path);
        self::assertStringContainsString('Edited contributor', $page);
        self::assertStringContainsString('$30.75', $page);
        self::assertStringNotContainsString('Faux contributor', $page);
    }

    private function get(string $path): string
    {
        $response = $this->http->request($path, headers: ['X-Test-Authorized: 1']);
        self::assertSame(200, $response['status']);
        return $response['body'];
    }

    /** @param array<string,string> $edits */
    private function submit(string $page, string $button, string $path, array $edits = []): void
    {
        $form = self::element($page, '//form[.//button[normalize-space(.)="' . $button . '"]]');
        self::assertSame('POST', strtoupper($form->getAttribute('method')));
        self::assertSame($path, $form->getAttribute('action'));
        $fields = [];
        foreach ($form->getElementsByTagName('input') as $input) {
            if ($input->hasAttribute('disabled')) {
                continue;
            }
            $name = $input->getAttribute('name');
            if ($input->getAttribute('type') === 'hidden') {
                $fields[$name] = $input->getAttribute('value');
            } elseif (!$input->hasAttribute('readonly') && array_key_exists($name, $edits)) {
                $fields[$name] = $edits[$name];
            }
        }
        self::assertSame([], array_diff_key($edits, $fields), 'Expected editable contribution fields.');
        self::assertNotEmpty($fields['csrf_token'] ?? '');

        $response = $this->post($form->getAttribute('action'), $fields, $this->http->origin());
        self::assertSame(200, $response['status']);
    }

    private static function element(string $html, string $query): DOMElement
    {
        $document = new DOMDocument();
        self::assertTrue($document->loadHTML($html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING));
        $elements = (new DOMXPath($document))->query($query);
        self::assertNotFalse($elements, $query);
        $element = $elements->item(0);
        self::assertInstanceOf(DOMElement::class, $element, $query);
        return $element;
    }

    /**
     * @param array<string,string> $fields
     * @return array{status:int,body:string,headers:string}
     */
    private function post(string $path, array $fields, ?string $origin = null): array
    {
        $headers = ['X-Test-Authorized: 1', 'Content-Type: application/x-www-form-urlencoded'];
        if ($origin !== null) {
            $headers[] = 'Origin: ' . $origin;
        }
        return $this->http->request($path, 'POST', http_build_query($fields), $headers);
    }
}
