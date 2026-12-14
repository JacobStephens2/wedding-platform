<?php

declare(strict_types=1);

namespace Wedding\Tests;

use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Wedding\AnnouncementComposer;
use Wedding\AnnouncementComposerRejection;
use Wedding\AnnouncementComposerView;
use Wedding\Tests\support\AnnouncementHttp;
use Wedding\Tests\support\LocalMariaDb;

final class AnnouncementComposerTest extends TestCase
{
    private const DEFAULTS = ['subject' => 'Default subject', 'body' => 'Default body', 'fromName' => 'Sample Couple'];

    public function testSampleComposerReadsRawGuestsOncePerRequest(): void
    {
        $email = 'original@example.test';
        $loads = 0;
        $composer = new AnnouncementComposer(
            static fn (): PDO => self::fail('Sample request tried to open Announcement storage'),
            static fn (): bool => self::fail('Sample request tried to send mail'),
            static fn (): ?string => null,
            static function () use (&$email, &$loads): array {
                ++$loads;
                return [['first_name' => 'Sample', 'last_name' => 'Guest', 'email' => $email, 'attending' => 'no']];
            },
        );

        $result = $composer->handle('POST', [], ['action' => 'preview', 'audience' => 'rsvp_no'], true, self::DEFAULTS);
        self::assertInstanceOf(AnnouncementComposerView::class, $result);
        self::assertSame('original@example.test', $result->preview[0]['email'] ?? null);
        self::assertSame('original@example.test', $result->panels['rsvp_no']['rows'][0]['recipient']['email'] ?? null);
        self::assertSame(0, $result->guestOptions['rsvp_yes']['count']);
        self::assertSame(1, $loads);

        $email = 'changed@example.test';
        $fresh = $composer->handle('GET', [], [], true, self::DEFAULTS);
        self::assertInstanceOf(AnnouncementComposerView::class, $fresh);
        self::assertSame('changed@example.test', $fresh->panels['rsvp_no']['rows'][0]['recipient']['email'] ?? null);
        self::assertSame(2, $loads);
    }

    /** @return array<string, array{array<string, string>, string, ?string}> */
    public static function sampleRequests(): array
    {
        return [
            'open composer' => [[], 'GET', null],
            'preview' => [['action' => 'preview'], 'POST', 'Preview only — no email sent. 6 recipients in this audience.'],
            'test send' => [
                ['action' => 'test_send', 'test_email' => 'tester@example.com'],
                'POST',
                'Sample mode — no test email actually sent.',
            ],
            'bulk send' => [
                ['action' => 'send_blast'],
                'POST',
                'Sample mode — no emails actually sent. Would have sent 6.',
            ],
            'save draft' => [['action' => 'save_draft'], 'POST', null],
            'delete draft' => [['action' => 'delete_draft', 'draft_id' => '1'], 'POST', null],
            'save audience' => [
                ['action' => 'save_audience', 'audience_name' => 'Sample list', 'custom_recipients' => 'guest@example.com'],
                'POST',
                null,
            ],
            'delete audience' => [['delete_audience_id' => '1'], 'POST', null],
        ];
    }

    /** @param array<string, string> $form */
    #[DataProvider('sampleRequests')]
    public function testSampleRequestsUseSampleGuestsWithoutOpeningStorageOrSendingMail(
        array $form,
        string $method,
        ?string $info,
    ): void {
        require_once __DIR__ . '/../private/admin_sample.php';
        $composer = new AnnouncementComposer(
            static fn (): PDO => self::fail('Sample request tried to open Announcement storage'),
            static fn (): bool => self::fail('Sample request tried to send mail'),
            static fn (string $token): ?string => $token === 'verified' ? null : 'Invalid CSRF token',
            \getSampleGuestRecords(...),
        );
        $result = $composer->handle($method, ['draft' => '1'], $form + ['csrf_token' => 'verified'], true, self::DEFAULTS);

        self::assertInstanceOf(AnnouncementComposerView::class, $result);
        self::assertSame(6, $result->guestOptions['all_with_email']['count']);
        self::assertSame($info, $result->notices['info'] ?? null);
        self::assertSame([], $result->drafts);
        self::assertSame([], $result->history);
    }

    public function testRejectedPostReturnsBeforeReadingEitherGuestSource(): void
    {
        $composer = new AnnouncementComposer(
            static fn (): PDO => self::fail('Rejected request tried to open Announcement storage'),
            static fn (): bool => self::fail('Rejected request tried to send mail'),
            static fn (string $token): ?string => $token === '' ? 'Invalid CSRF token' : null,
            static fn (): array => self::fail('Rejected request tried to load sample guests'),
        );

        foreach ([false, true] as $sampleMode) {
            $result = $composer->handle('POST', [], ['action' => 'send_blast'], $sampleMode, self::DEFAULTS);
            self::assertInstanceOf(AnnouncementComposerRejection::class, $result);
            self::assertSame('Invalid CSRF token', $result->message);
        }
    }

    public function testBulkDeliveryAndPanelUseTheSameGuestRowsUntilTheNextRequest(): void
    {
        $database = new LocalMariaDb();
        try {
            AnnouncementHttp::createSchema($database);
            $pdo = $database->pdo;
            $pdo->exec("INSERT INTO guests (first_name, last_name, email) VALUES ('Live', 'Guest', 'original@example.test')");
            $sent = [];
            $composer = new AnnouncementComposer(
                static fn (): PDO => $pdo,
                static function (string $email) use ($pdo, &$sent): bool {
                    $sent[] = $email;
                    $pdo->exec("UPDATE guests SET email = 'changed@example.test' WHERE first_name = 'Live'");
                    return true;
                },
                static fn (): ?string => null,
                static fn (): array => self::fail('Live request tried to load sample guests'),
            );

            $result = $composer->handle('POST', [], ['action' => 'send_blast'], false, self::DEFAULTS);
            self::assertInstanceOf(AnnouncementComposerView::class, $result);
            self::assertSame('Sent to all 1 recipients.', $result->notices['success'] ?? null);
            self::assertSame(['original@example.test'], $sent);
            self::assertSame('original@example.test', $result->panels['all_with_email']['emailsCsv']);

            $fresh = $composer->handle('POST', [], ['action' => 'preview'], false, self::DEFAULTS);
            self::assertInstanceOf(AnnouncementComposerView::class, $fresh);
            self::assertSame('changed@example.test', $fresh->preview[0]['email'] ?? null);
            self::assertSame('changed@example.test', $fresh->panels['all_with_email']['emailsCsv']);
        } finally {
            $database->close();
        }
    }

    public function testUnavailableGuestReadShowsAnActionErrorAndAnUnavailableCount(): void
    {
        $database = new LocalMariaDb();
        try {
            AnnouncementHttp::createSchema($database);
            $database->pdo->exec('RENAME TABLE guests TO temporarily_unavailable_guests');
            $composer = new AnnouncementComposer(
                static fn (): PDO => $database->pdo,
                static fn (): bool => self::fail('Preview tried to send mail'),
                static fn (): ?string => null,
                static fn (): array => self::fail('Live request tried to load sample guests'),
            );

            $result = $composer->handle('POST', [], ['action' => 'preview'], false, self::DEFAULTS);
            self::assertInstanceOf(AnnouncementComposerView::class, $result);
            self::assertStringStartsWith('Database error: ', $result->notices['error'] ?? '');
            self::assertNull($result->preview);
            self::assertNull($result->guestOptions['all_with_email']['count']);
            self::assertSame([], $result->panels['all_with_email']['rows']);

            $database->pdo->exec('RENAME TABLE temporarily_unavailable_guests TO guests');
            $recovered = $composer->handle('POST', [], ['action' => 'preview'], false, self::DEFAULTS);
            self::assertInstanceOf(AnnouncementComposerView::class, $recovered);
            self::assertSame([], $recovered->preview);
            self::assertSame(0, $recovered->guestOptions['all_with_email']['count']);
            self::assertArrayNotHasKey('error', $recovered->notices);
        } finally {
            $database->close();
        }
    }

    public function testBulkSendRestoresPhpExecutionSettings(): void
    {
        $database = new LocalMariaDb();
        $originalTimeLimit = (int) ini_get('max_execution_time');
        $originalIgnoreAbort = (bool) ignore_user_abort(false);
        try {
            AnnouncementHttp::createSchema($database);
            set_time_limit(30);
            $composer = new AnnouncementComposer(
                static fn (): PDO => $database->pdo,
                static function (string $email): bool {
                    self::assertSame('guest@example.com', $email);
                    self::assertSame(1, ignore_user_abort());
                    self::assertSame('0', ini_get('max_execution_time'));
                    return true;
                },
                static fn (): ?string => null,
                static fn (): array => self::fail('Live request tried to load sample guests'),
            );

            $result = $composer->handle('POST', [], [
                'action' => 'send_blast', 'audience' => 'custom', 'custom_recipients' => 'guest@example.com',
            ], false, self::DEFAULTS);

            self::assertInstanceOf(AnnouncementComposerView::class, $result);
            self::assertSame('Sent to all 1 recipients.', $result->notices['success'] ?? null);
            self::assertSame(0, ignore_user_abort());
            self::assertSame('30', ini_get('max_execution_time'));
        } finally {
            set_time_limit($originalTimeLimit);
            ignore_user_abort($originalIgnoreAbort);
            $database->close();
        }
    }
}
