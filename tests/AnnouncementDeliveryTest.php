<?php

declare(strict_types=1);

namespace Wedding\Tests;

use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Throwable;
use Wedding\AnnouncementDelivery;
use Wedding\Tests\support\LocalMariaDb;

/** @phpstan-import-type MailOptions from AnnouncementDelivery */
final class AnnouncementDeliveryTest extends TestCase
{
    private const MESSAGE = [
        'subject' => '  Hello {{first_name}} {{last_name}}  ',
        'markdown' => "**Hi {{first_name}} {{last_name}}**\n\n<b>untrusted</b>\n",
        'fromName' => 'Sample Couple',
        'replyTo' => 'hosts@example.com',
    ];
    private const RECIPIENTS = [
        ['first_name' => ' Zoe ', 'last_name' => ' Zebra ', 'email' => 'zoe@example.com'],
        ['first_name' => '0', 'last_name' => ' Cedar ', 'email' => 'blair@example.com'],
        ['first_name' => ' ', 'last_name' => null, 'email' => 'alex@example.com'],
    ];

    private static LocalMariaDb $database;
    /** @var list<array{string, string, string, ?string, MailOptions}> */
    private array $attempts = [];
    /** @var list<int|float> */
    private array $attemptTimes = [];

    public static function setUpBeforeClass(): void
    {
        self::$database = new LocalMariaDb();
        try {
            $sql = dirname(__DIR__) . '/private/sql/';
            foreach (['create_email_blasts_table', 'create_announcement_drafts_table',
                'add_custom_recipients_to_announcements'] as $migration) {
                self::$database->pdo->exec((string) file_get_contents($sql . $migration . '.sql'));
            }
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

    protected function setUp(): void
    {
        self::$database->pdo->exec('TRUNCATE TABLE email_blasts');
    }

    /** @return array<string, array{bool}> */
    public static function mailResults(): array
    {
        return ['accepted' => [true], 'rejected' => [false]];
    }

    #[DataProvider('mailResults')]
    public function testTestSendReturnsTheMailResultAndLeavesNoHistory(bool $result): void
    {
        $delivery = $this->recordDelivery($result);
        self::assertSame($result, $delivery->sendTest(self::MESSAGE, 'tester@example.com'));
        self::assertSame([[
            'tester@example.com',
            '[TEST]   Hello Test Recipient  ',
            "<p><strong>Hi Test Recipient</strong></p>\n<p>&lt;b&gt;untrusted&lt;/b&gt;</p>",
            'hosts@example.com',
            ['isHtml' => true, 'fromName' => 'Sample Couple', 'altBody' => "**Hi Test Recipient**\n\n<b>untrusted</b>\n"],
        ]], $this->attempts);
        self::assertSame([], $this->history());
    }

    public function testBulkSendContinuesAfterFailuresAndStoresTheOriginalAnnouncement(): void
    {
        $delivery = $this->recordDelivery(false, true, false);
        $rawCustomText = "  Zoe Zebra <zoe@example.com>\r\n alex@example.com \n";

        $result = $delivery->sendBulk(self::MESSAGE, 'custom_7', self::RECIPIENTS, $rawCustomText);
        $finished = hrtime(true);
        self::assertSame(['sent' => 1, 'failed' => 2], $result);
        self::assertSame(['zoe@example.com', 'blair@example.com', 'alex@example.com'], array_column($this->attempts, 0));
        self::assertSame([
            'zoe@example.com',
            '  Hello Zoe Zebra  ',
            "<p><strong>Hi Zoe Zebra</strong></p>\n<p>&lt;b&gt;untrusted&lt;/b&gt;</p>",
            'hosts@example.com',
            ['isHtml' => true, 'fromName' => 'Sample Couple', 'altBody' => "**Hi Zoe Zebra**\n\n<b>untrusted</b>\n"],
        ], $this->attempts[0]);
        self::assertSame('  Hello Friend Cedar  ', $this->attempts[1][1]);
        self::assertSame('  Hello Friend   ', $this->attempts[2][1]);
        self::assertGreaterThanOrEqual(150_000_000, $this->attemptTimes[1] - $this->attemptTimes[0]);
        self::assertGreaterThanOrEqual(150_000_000, $this->attemptTimes[2] - $this->attemptTimes[1]);
        self::assertGreaterThanOrEqual(150_000_000, $finished - $this->attemptTimes[2]);
        self::assertSame([[
            'audience' => 'custom_7',
            'subject' => self::MESSAGE['subject'],
            'body' => self::MESSAGE['markdown'],
            'body_is_html' => 0,
            'reply_to' => 'hosts@example.com',
            'recipient_count' => 3,
            'sent_count' => 1,
            'failed_count' => 2,
            'failed_recipients' => "Zoe   Zebra <zoe@example.com>\n <alex@example.com>",
            'custom_recipients' => $rawCustomText,
        ]], $this->history());
    }

    public function testSuccessfulBulkSendStoresNullForNoReplyToNoFailuresAndBlankCustomText(): void
    {
        $delivery = $this->recordDelivery(true);
        $message = [...self::MESSAGE, 'replyTo' => null];

        self::assertSame(['sent' => 1, 'failed' => 0], $delivery->sendBulk($message, 'rsvp_yes', [self::RECIPIENTS[0]], " \r\n\t"));
        self::assertCount(1, $this->attempts);
        self::assertNull($this->attempts[0][3]);
        self::assertSame([[
            'audience' => 'rsvp_yes',
            'subject' => self::MESSAGE['subject'],
            'body' => self::MESSAGE['markdown'],
            'body_is_html' => 0,
            'reply_to' => null,
            'recipient_count' => 1,
            'sent_count' => 1,
            'failed_count' => 0,
            'failed_recipients' => null,
            'custom_recipients' => null,
        ]], $this->history());
    }

    public function testBulkDeliveryCountsSurviveARejectedHistoryInsert(): void
    {
        $database = self::$database->pdo;
        $database->exec(<<<'SQL'
            CREATE TRIGGER reject_email_history BEFORE INSERT ON email_blasts FOR EACH ROW
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Test fixture rejected Email history'
            SQL);
        try {
            $delivery = $this->recordDelivery(true, false, true);
            self::assertSame(['sent' => 2, 'failed' => 1], $delivery->sendBulk(self::MESSAGE, 'all_with_email', self::RECIPIENTS, ''));
            self::assertSame(['zoe@example.com', 'blair@example.com', 'alex@example.com'], array_column($this->attempts, 0));
            self::assertSame([], $this->history());
        } finally {
            $database->exec('DROP TRIGGER reject_email_history');
        }
    }

    public function testBulkSendPropagatesAMailExceptionAndLeavesNoHistory(): void
    {
        $mailError = new RuntimeException('Mail adapter threw during delivery');
        $delivery = $this->recordDelivery(true, $mailError);
        try {
            $delivery->sendBulk(self::MESSAGE, 'all_with_email', self::RECIPIENTS, '');
            self::fail('Expected the mail exception to propagate');
        } catch (RuntimeException $error) {
            self::assertSame($mailError, $error);
        }
        self::assertSame(['zoe@example.com', 'blair@example.com'], array_column($this->attempts, 0));
        self::assertSame([], $this->history());
    }

    private function recordDelivery(bool|RuntimeException ...$results): AnnouncementDelivery
    {
        return new AnnouncementDelivery(self::$database->pdo,
            function (string $to, string $subject, string $html, ?string $replyTo, array $options) use ($results): bool {
                $result = $results[count($this->attempts)] ?? throw new RuntimeException('Unexpected mail attempt');
                $this->attempts[] = [$to, $subject, $html, $replyTo, $options];
                $this->attemptTimes[] = hrtime(true);
                if ($result instanceof RuntimeException) {
                    throw $result;
                }
                return $result;
            });
    }

    /** @return array<mixed> */
    private function history(): array
    {
        $statement = self::$database->pdo->query('SELECT audience, subject, body, body_is_html, reply_to,
            recipient_count, sent_count, failed_count, failed_recipients, custom_recipients FROM email_blasts');
        if ($statement === false) {
            throw new RuntimeException('Cannot read Email history');
        }
        return $statement->fetchAll(PDO::FETCH_ASSOC);
    }
}
