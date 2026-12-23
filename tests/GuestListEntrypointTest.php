<?php

declare(strict_types=1);

namespace Wedding\Tests;

use LogicException;
use PDO;
use PDOStatement;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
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
        self::$database = new LocalMariaDb();
        GuestListHttp::createSchema(self::database());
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

    /** @return iterable<string,array{array<string,string>,string,list<array{string,int,int}>,string}> */
    public static function actions(): iterable
    {
        $alex = ['Alex', 0, 0];
        $blair = ['Blair', 1, 1];

        yield 'add' => [
            ['add_guest' => '1', 'first_name' => 'Casey'],
            'added=1', [$alex, $blair, ['Casey', 0, 0]], 'Oakville',
        ];
        yield 'update guest and address' => [
            ['update_guest' => '1', 'guest_id' => '1', 'first_name' => 'Avery', 'mailing_group' => '10', 'city' => 'Pineville'],
            'updated=1', [['Avery', 0, 0], $blair], 'Pineville',
        ];
        yield 'delete' => [
            ['delete' => '1'],
            'deleted=1', [$blair], 'Oakville',
        ];
        yield 'bulk mark rehearsal' => [
            ['bulk_action' => 'mark_rehearsal', 'guest_ids' => '1,2'],
            'updated=1', [['Alex', 1, 0], $blair], 'Oakville',
        ];
        yield 'bulk unmark rehearsal' => [
            ['bulk_action' => 'unmark_rehearsal', 'guest_ids' => '2'],
            'updated=1', [$alex, ['Blair', 0, 1]], 'Oakville',
        ];
        yield 'bulk mark child' => [
            ['bulk_action' => 'mark_child', 'guest_ids' => '1'],
            'updated=1', [['Alex', 0, 1], $blair], 'Oakville',
        ];
        yield 'bulk unmark child' => [
            ['bulk_action' => 'unmark_child', 'guest_ids' => '2'],
            'updated=1', [$alex, ['Blair', 1, 0]], 'Oakville',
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
     * @param array<string,string> $fields
     * @param list<array{string,int,int}> $guests
     */
    #[DataProvider('actions')]
    public function testVerifiedActionSucceeds(array $fields, string $redirect, array $guests, string $city): void
    {
        $response = $this->post($fields + ['csrf_token' => $this->formToken()], $this->http->origin);
        self::assertSame(302, $response['status'], $response['body']);
        self::assertStringContainsString('Location: /admin-guests?' . $redirect, $response['headers']);
        $guestRows = $this->query('SELECT first_name, rehearsal_invited, is_child FROM guests ORDER BY id');
        self::assertSame($guests, $guestRows->fetchAll(PDO::FETCH_NUM));
        self::assertSame($city, $this->query('SELECT city FROM mailing_addresses WHERE mailing_group = 10')->fetchColumn());
    }

    public function testOldDeleteLinkLeavesGuestsInPlace(): void
    {
        $before = $this->state();
        $response = $this->get('/admin-guests?delete=1');

        self::assertSame(200, $response['status'], $response['headers']);
        self::assertSame($before, $this->state());
    }

    private function formToken(): string
    {
        $page = $this->get('/admin-guests');
        self::assertSame(200, $page['status']);
        if (preg_match('/name="csrf_token" value="([^"]+)"/', $page['body'], $match) !== 1) {
            self::fail('Guest list did not render a form token');
        }
        return $match[1];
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
    private function post(array $fields, string $origin): array
    {
        return LocalHttpRequest::send($this->http->origin . '/admin-guests', 'POST', http_build_query($fields), [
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
