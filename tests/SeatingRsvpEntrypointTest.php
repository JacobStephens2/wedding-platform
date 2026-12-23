<?php

declare(strict_types=1);

namespace Wedding\Tests;

use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Throwable;
use Wedding\Tests\support\GuestListHttp;
use Wedding\Tests\support\LocalHttpRequest;
use Wedding\Tests\support\LocalMariaDb;

final class SeatingRsvpEntrypointTest extends TestCase
{
    private static LocalMariaDb $database;
    private static GuestListHttp $http;

    public static function setUpBeforeClass(): void
    {
        LocalHttpRequest::requireCurl();
        self::$database = new LocalMariaDb();
        try {
            GuestListHttp::createSeatingSchema(self::$database);
            self::$http = new GuestListHttp(self::$database);
        } catch (Throwable $error) {
            self::$database->close();
            throw $error;
        }
    }

    public static function tearDownAfterClass(): void
    {
        try {
            self::$http->close();
        } finally {
            self::$database->close();
        }
    }

    protected function setUp(): void
    {
        GuestListHttp::seedSeating(self::$database);
    }

    /** @return iterable<string, array{string, array<string, mixed>}> */
    public static function actions(): iterable
    {
        $seating = [
            'move_guest' => ['guest_id' => 1, 'table_id' => 2],
            'update_table' => ['table_id' => 1, 'name' => 'Willow'],
            'add_table' => ['table_name' => 'Aspen'],
            'delete_table' => ['table_id' => 2],
            'reassign_number' => ['table_id' => 2, 'new_number' => 1],
            'reorder_seats' => ['table_id' => 1, 'seat_entries' => ['p1', 1]],
            'set_plus_one_seat_before' => ['guest_id' => 1, 'before' => 1],
            'save_positions' => ['positions' => [['table_id' => 1, 'pos_x' => 45, 'pos_y' => 55]]],
        ];
        foreach (['seating', 'rehearsal-seating'] as $endpoint) {
            foreach ($seating as $action => $fields) {
                yield "$endpoint $action" => [$endpoint, ['action' => $action] + $fields];
            }
        }
        yield 'rehearsal invitation' => ['rehearsal-seating', [
            'action' => 'set_rehearsal_invited', 'guest_id' => 1, 'invited' => 0, 'plus_one' => 0,
        ]];
        yield 'admin RSVP' => ['admin-submit-rsvp', [
            'guests' => [['id' => 1, 'ceremony_attending' => 'yes', 'reception_attending' => 'yes']],
        ]];
    }

    /** @param array<string, mixed> $fields */
    #[DataProvider('actions')]
    public function testMissingTokenCannotChangeData(string $endpoint, array $fields): void
    {
        $before = self::snapshot();
        $response = self::request($endpoint, 'POST', $fields);

        self::assertTrue($before === self::snapshot(), 'A POST without a CSRF token changed fixture data.');
        self::assertSame(403, $response['status'], $response['body']);
        self::assertSame('Invalid CSRF token', self::decode($response['body'])['error']);
    }

    /** @param array<string, mixed> $fields */
    #[DataProvider('actions')]
    public function testOnlyVerifiedPostsCanChangeData(string $endpoint, array $fields): void
    {
        $before = self::snapshot();
        $verified = ['X-CSRF-Token' => GuestListHttp::CSRF_TOKEN];

        $get = self::request($endpoint, 'GET', $fields, $verified);
        self::assertSame(405, $get['status'], $get['body']);
        self::assertSame($before, self::snapshot());

        $wrongOrigin = self::request($endpoint, 'POST', $fields, $verified + ['Origin' => 'http://example.invalid']);
        self::assertSame(403, $wrongOrigin['status'], $wrongOrigin['body']);
        self::assertSame('Invalid request origin', self::decode($wrongOrigin['body'])['error']);
        self::assertSame($before, self::snapshot());

        $accepted = self::request($endpoint, 'POST', $fields, $verified);
        self::assertSame(200, $accepted['status'], $accepted['body']);
        self::assertSame(true, self::decode($accepted['body'])['success']);
        self::assertNotSame($before, self::snapshot(), 'A verified POST did not change fixture data.');
    }

    public function testRehearsalGuestSearchIsReadOnly(): void
    {
        $before = self::snapshot();
        $response = self::request('rehearsal-seating', 'POST', ['action' => 'search_guests', 'query' => 'Alex']);

        self::assertSame(200, $response['status'], $response['body']);
        $guests = self::decode($response['body'])['guests'];
        self::assertIsArray($guests);
        self::assertCount(1, $guests);
        self::assertIsArray($guests[0]);
        self::assertSame('Alex Arbor', $guests[0]['name']);
        self::assertSame($before, self::snapshot());
    }

    /** @return array<string, array<mixed>> */
    private static function snapshot(): array
    {
        $snapshot = [];
        foreach (['guests', 'seating_tables', 'rehearsal_seating_tables'] as $table) {
            $rows = self::$database->pdo->query("SELECT * FROM $table ORDER BY id");
            self::assertNotFalse($rows);
            $snapshot[$table] = $rows->fetchAll(PDO::FETCH_ASSOC);
        }
        return $snapshot;
    }

    /** @return array<mixed> */
    private static function decode(string $body): array
    {
        $decoded = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);
        return $decoded;
    }

    /**
     * @param non-empty-string $method
     * @param array<string, mixed> $fields
     * @param array<string, string> $extraHeaders
     * @return array{status: int, body: string, headers: string}
     */
    private static function request(string $endpoint, string $method, array $fields, array $extraHeaders = []): array
    {
        $cookie = $endpoint === 'rehearsal-seating' ? GuestListHttp::REHEARSAL_SESSION_COOKIE : GuestListHttp::SESSION_COOKIE;
        $headers = $extraHeaders + [
            'Cookie' => $cookie,
            'Content-Type' => 'application/json',
            'Origin' => self::$http->origin,
        ];
        $headerLines = [];
        foreach ($headers as $name => $value) {
            $headerLines[] = "$name: $value";
        }
        $query = $method === 'GET' ? '?' . http_build_query($fields) : '';
        $body = $method === 'GET' ? '' : json_encode($fields, JSON_THROW_ON_ERROR);
        return LocalHttpRequest::send(self::$http->origin . '/api/' . $endpoint . $query, $method, $body, $headerLines);
    }
}
