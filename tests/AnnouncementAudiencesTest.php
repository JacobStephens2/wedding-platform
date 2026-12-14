<?php

declare(strict_types=1);

namespace Wedding\Tests;

use PDO;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Throwable;
use Wedding\AnnouncementAudiences;
use Wedding\Tests\support\AnnouncementHttp;
use Wedding\Tests\support\LocalMariaDb;

final class AnnouncementAudiencesTest extends TestCase
{
    private static LocalMariaDb $database;

    public static function setUpBeforeClass(): void
    {
        self::$database = new LocalMariaDb();
        try {
            AnnouncementHttp::createSchema(self::$database);
            self::$database->pdo->exec(<<<'SQL'
                INSERT INTO guests (first_name, last_name, email, attending, ceremony_attending, reception_attending, rehearsal_invited)
                VALUES ('Zoe', 'delta', 'Zoe@example.test', 'yes', 'yes', 'no', 0),
                       ('Alex', 'delta', 'ALEX@example.test', 'yes', 'no', 'yes', 1),
                       ('Blair', 'Elm', 'alex@example.test', 'no', 'no', 'no', 0),
                       (' No surname ', NULL, 'first@example.test', NULL, NULL, NULL, 1),
                       ('No email', 'Arbor', NULL, 'yes', 'yes', 'yes', 1),
                       ('Empty email', 'Arbor', '', 'yes', 'yes', 'yes', 1),
                       ('Space email', 'Arbor', ' ', 'yes', 'yes', 'yes', 1);
                SQL);
        } catch (Throwable $error) {
            self::$database->close();
            throw $error;
        }
    }

    public static function tearDownAfterClass(): void
    {
        if (isset(self::$database)) {
            self::$database->close();
        }
    }

    public function testGuestLabelsMatchTheComposerPicker(): void
    {
        self::assertSame([
            'all_with_email' => 'All invited guests with email',
            'rsvp_yes' => "RSVP'd Yes (any event)",
            'attending_ceremony' => 'Attending Ceremony',
            'attending_reception' => 'Attending Reception',
            'rsvp_no' => "RSVP'd No",
            'no_response' => 'No RSVP response yet',
            'rehearsal_invited' => 'Rehearsal-invited guests',
        ], AnnouncementAudiences::guestLabels());
    }

    public function testLiveGuestAudiencesReturnOrderedRowsWithEmail(): void
    {
        $audiences = AnnouncementAudiences::fromLive(static fn (): PDO => self::$database->pdo);
        $first = ['first_name' => ' No surname ', 'last_name' => null, 'email' => 'first@example.test'];
        $alex = ['first_name' => 'Alex', 'last_name' => 'delta', 'email' => 'ALEX@example.test'];
        $zoe = ['first_name' => 'Zoe', 'last_name' => 'delta', 'email' => 'Zoe@example.test'];
        $blair = ['first_name' => 'Blair', 'last_name' => 'Elm', 'email' => 'alex@example.test'];

        foreach ([
            'all_with_email' => [$first, $alex, $zoe, $blair],
            'rsvp_yes' => [$alex, $zoe],
            'attending_ceremony' => [$zoe],
            'attending_reception' => [$alex],
            'rsvp_no' => [$blair],
            'no_response' => [$first],
            'rehearsal_invited' => [$first, $alex],
        ] as $audience => $expected) {
            self::assertSame($expected, $audiences->guestRows($audience), $audience);
        }
    }

    public function testNonGuestAudiencesDoNotOpenLiveStorage(): void
    {
        $audiences = AnnouncementAudiences::fromLive(
            static fn (): PDO => self::fail('Non-guest audience opened storage'),
        );

        foreach (['custom', 'custom_1', 'not_an_audience'] as $audience) {
            self::assertSame([], $audiences->guestRows($audience), $audience);
        }
    }

    public function testSuccessfulEmptyReadIsReusedAfterGuestsChange(): void
    {
        $pdo = self::$database->pdo;
        $audiences = AnnouncementAudiences::fromLive(static fn (): PDO => $pdo);
        $pdo->beginTransaction();
        try {
            $pdo->exec("UPDATE guests SET attending = 'yes' WHERE attending = 'no'");
            $before = $audiences->guestRows('rsvp_no');

            $pdo->exec("UPDATE guests SET attending = 'no' WHERE first_name = 'Blair'");
            $after = $audiences->guestRows('rsvp_no');
            self::assertSame([[], []], [$before, $after]);
            $fresh = AnnouncementAudiences::fromLive(static fn (): PDO => $pdo);
            self::assertSame(['alex@example.test'], array_column($fresh->guestRows('rsvp_no'), 'email'));
        } finally {
            $pdo->rollBack();
        }
    }

    public function testFalseQueryResultSurfacesAsAnExceptionAndCanBeRetried(): void
    {
        $database = self::$database;
        $silentConnection = new PDO($database->dsn, $database->username, '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_SILENT]);
        $audiences = AnnouncementAudiences::fromLive(static fn (): PDO => $silentConnection);
        $database->pdo->exec('RENAME TABLE guests TO temporarily_unavailable_guests');
        try {
            $audiences->guestRows('rsvp_no');
            self::fail('Failed query returned guest rows');
        } catch (RuntimeException $error) {
            self::assertStringContainsString('guests', $error->getMessage());
        } finally {
            $database->pdo->exec('RENAME TABLE temporarily_unavailable_guests TO guests');
        }

        self::assertSame(['alex@example.test'], array_column($audiences->guestRows('rsvp_no'), 'email'));
    }
}
