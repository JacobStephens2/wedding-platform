<?php

declare(strict_types=1);

namespace Wedding\Tests;

use DOMDocument;
use DOMElement;
use DOMXPath;
use LogicException;
use PDO;
use PDOStatement;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Throwable;
use Wedding\Tests\support\GuestListHttp;
use Wedding\Tests\support\LocalHttpRequest;
use Wedding\Tests\support\LocalMariaDb;

final class GuestListEntrypointTest extends TestCase
{
    private static ?LocalMariaDb $database = null;
    private GuestListHttp $http;

    public static function setUpBeforeClass(): void
    {
        LocalHttpRequest::requireCurl();
        $database = new LocalMariaDb();
        try {
            GuestListHttp::createSchema($database);
        } catch (Throwable $error) {
            $database->close();
            throw $error;
        }
        self::$database = $database;
    }

    public static function tearDownAfterClass(): void
    {
        self::$database?->close();
        self::$database = null;
    }

    protected function setUp(): void
    {
        GuestListHttp::seed(self::database());
        $this->http = new GuestListHttp(self::database());
    }

    protected function tearDown(): void
    {
        if (isset($this->http)) {
            $this->http->close();
        }
    }

    private static function database(): LocalMariaDb
    {
        return self::$database ?? throw new LogicException('Database fixture not started');
    }

    /**
     * @return iterable<string,array{non-empty-array<string,string>,string,
     *     list<array{first_name:string,rehearsal_invited:int,is_child:int}>,string}>
     */
    public static function actions(): iterable
    {
        $guest = static fn (string $name, int $rehearsalInvited = 0, int $isChild = 0): array => [
            'first_name' => $name,
            'rehearsal_invited' => $rehearsalInvited,
            'is_child' => $isChild,
        ];
        $alex = $guest('Alex');
        $blair = $guest('Blair', rehearsalInvited: 1, isChild: 1);

        yield 'add' => [
            ['add_guest' => '1', 'first_name' => 'Casey'],
            'added=1', [$alex, $blair, $guest('Casey')], 'Oakville',
        ];
        yield 'update guest and address' => [
            ['update_guest' => '1', 'guest_id' => '1', 'first_name' => 'Avery', 'mailing_group' => '10', 'city' => 'Pineville'],
            'updated=1', [$guest('Avery'), $blair], 'Pineville',
        ];
        yield 'delete' => [
            ['delete' => '1'],
            'deleted=1', [$blair], 'Oakville',
        ];
        yield 'bulk mark rehearsal' => [
            ['bulk_action' => 'mark_rehearsal', 'guest_ids' => '1,2'],
            'updated=1', [$guest('Alex', rehearsalInvited: 1), $blair], 'Oakville',
        ];
        yield 'bulk unmark rehearsal' => [
            ['bulk_action' => 'unmark_rehearsal', 'guest_ids' => '2'],
            'updated=1', [$alex, $guest('Blair', isChild: 1)], 'Oakville',
        ];
        yield 'bulk mark child' => [
            ['bulk_action' => 'mark_child', 'guest_ids' => '1'],
            'updated=1', [$guest('Alex', isChild: 1), $blair], 'Oakville',
        ];
        yield 'bulk unmark child' => [
            ['bulk_action' => 'unmark_child', 'guest_ids' => '2'],
            'updated=1', [$alex, $guest('Blair', rehearsalInvited: 1)], 'Oakville',
        ];
    }

    /** @return iterable<string,array{array<string,string>}> */
    public static function unverifiedActions(): iterable
    {
        foreach (self::actions() as $name => [$fields]) {
            yield $name => [$fields];
        }
    }

    /** @param array<string,string> $fields */
    #[DataProvider('unverifiedActions')]
    public function testUnverifiedActionIsRefused(array $fields): void
    {
        $before = $this->state();

        $missingToken = $this->post($fields, $this->http->origin);
        self::assertSame(403, $missingToken['status'], $missingToken['headers']);
        self::assertStringContainsString('Invalid CSRF token', $missingToken['body']);
        self::assertStringContainsString('<a href="/admin-guests">Return to Guest List</a>', $missingToken['body']);
        self::assertSame($before, $this->state());

        $wrongOrigin = $this->post($fields + ['csrf_token' => GuestListHttp::CSRF_TOKEN], 'https://other.example');
        self::assertSame(403, $wrongOrigin['status'], $wrongOrigin['headers']);
        self::assertStringContainsString('Invalid request origin', $wrongOrigin['body']);
        self::assertSame($before, $this->state());
    }

    /**
     * @param non-empty-array<string,string> $fields
     * @param list<array{first_name:string,rehearsal_invited:int,is_child:int}> $guests
     */
    #[DataProvider('actions')]
    public function testVerifiedActionSucceeds(array $fields, string $redirect, array $guests, string $city): void
    {
        [$path, $submission] = $this->formSubmission($fields);
        $response = $this->post($submission, $this->http->origin, $path);
        self::assertSame(302, $response['status'], $response['body']);
        self::assertStringContainsString('Location: /admin-guests?' . $redirect, $response['headers']);
        $guestRows = $this->query('SELECT first_name, rehearsal_invited, is_child FROM guests ORDER BY id');
        self::assertSame($guests, $guestRows->fetchAll(PDO::FETCH_ASSOC));
        self::assertSame($city, $this->query('SELECT city FROM mailing_addresses WHERE mailing_group = 10')->fetchColumn());
    }

    public function testOldDeleteLinkLeavesGuestsInPlace(): void
    {
        $before = $this->state();
        $response = $this->get('/admin-guests?delete=1');

        self::assertSame(200, $response['status'], $response['headers']);
        self::assertSame($before, $this->state());
    }

    /**
     * @param non-empty-array<string,string> $fields
     * @return array{string,array<string,string>}
     */
    private function formSubmission(array $fields): array
    {
        $path = isset($fields['update_guest']) ? '/admin-guests?edit=1' : '/admin-guests';
        $page = $this->get($path);
        self::assertSame(200, $page['status']);

        $document = new DOMDocument();
        self::assertTrue($document->loadHTML($page['body'], LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING));
        $xpath = new DOMXPath($document);
        $action = array_key_first($fields);
        $value = $fields[$action];
        $forms = $xpath->query("//form[(.//input[@type='hidden'] | .//button[@type='submit'])"
            . "[@name='$action' and @value='$value' and not(@disabled)]]");
        self::assertNotFalse($forms);
        self::assertSame(1, $forms->length, "Expected one form for $action=$value");
        $form = $forms->item(0);
        self::assertInstanceOf(DOMElement::class, $form);
        $actionUrl = $form->getAttribute('action');
        self::assertSame('/admin-guests', $actionUrl);
        self::assertSame('POST', strtoupper($form->getAttribute('method')));
        $token = $xpath->evaluate('string(.//input[@type="hidden" and @name="csrf_token"]/@value)', $form);
        self::assertSame(GuestListHttp::CSRF_TOKEN, $token);

        $submission = ['csrf_token' => $token, $action => $value];
        foreach (array_diff_key($fields, $submission) as $name => $fieldValue) {
            $selector = ".//input[@name='$name' and not(@disabled) and not(@readonly)]";
            $controls = $xpath->query($selector, $form);
            self::assertNotFalse($controls);
            self::assertCount(1, $controls, "Expected a guest form control for $name.");
            $control = $controls->item(0);
            self::assertInstanceOf(DOMElement::class, $control);
            if ($control->getAttribute('type') === 'hidden' && $name !== 'guest_ids') {
                self::assertSame($fieldValue, $control->getAttribute('value'), $name);
            }
            $submission[$control->getAttribute('name')] = $fieldValue;
        }
        return [$actionUrl, $submission];
    }

    /** @return array{status:int,body:string,headers:string} */
    private function get(string $path): array
    {
        return LocalHttpRequest::send($this->http->origin . $path, 'GET', '', ['Cookie: ' . GuestListHttp::SESSION_COOKIE]);
    }

    /**
     * @param array<string,string> $fields
     * @return array{status:int,body:string,headers:string}
     */
    private function post(array $fields, string $origin, string $path = '/admin-guests'): array
    {
        return LocalHttpRequest::send($this->http->origin . $path, 'POST', http_build_query($fields), [
            'Cookie: ' . GuestListHttp::SESSION_COOKIE,
            'Origin: ' . $origin,
            'Content-Type: application/x-www-form-urlencoded',
        ]);
    }

    /** @return array{array<mixed>,array<mixed>} */
    private function state(): array
    {
        return [
            $this->query('SELECT * FROM guests ORDER BY id')->fetchAll(),
            $this->query('SELECT * FROM mailing_addresses ORDER BY mailing_group')->fetchAll(),
        ];
    }

    private function query(string $sql): PDOStatement
    {
        return self::database()->pdo->query($sql) ?: throw new LogicException('Guest fixture query failed');
    }
}
