<?php

declare(strict_types=1);

namespace Wedding\Tests;

use PDO;
use PDOStatement;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Wedding\AnnouncementAudiences;
use Wedding\AnnouncementComposer;
use Wedding\AnnouncementComposerRejection;
use Wedding\AnnouncementComposerView;
use Wedding\Tests\support\AnnouncementHttp;
use Wedding\Tests\support\LocalMariaDb;

final class AnnouncementComposerTest extends TestCase
{
    private const DEFAULTS = ['subject' => 'Default subject', 'body' => 'Default body', 'fromName' => 'Sample Couple'];

    public function testSampleComposerUsesItsSuppliedGuestRows(): void
    {
        $composer = new AnnouncementComposer(
            static fn (): PDO => self::fail('Sample request tried to open Announcement storage'),
            static fn (): bool => self::fail('Sample request tried to send mail'),
            static fn (): ?string => null,
            static fn (string $audience): array => $audience === 'all_with_email'
                ? [['first_name' => 'Sample', 'last_name' => 'Guest', 'email' => 'injected@example.com']]
                : [],
        );

        $result = $composer->handle('GET', [], [], true, self::DEFAULTS);

        self::assertInstanceOf(AnnouncementComposerView::class, $result);
        self::assertSame('injected@example.com', $result->panels['all_with_email']['rows'][0]['recipient']['email'] ?? null);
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
            \getSampleAnnouncementAudienceRows(...),
        );
        $result = $composer->handle($method, ['draft' => '1'], $form + ['csrf_token' => 'verified'], true, self::DEFAULTS);

        self::assertInstanceOf(AnnouncementComposerView::class, $result);
        self::assertSame(6, $result->guestOptions['all_with_email']['count']);
        self::assertSame($info, $result->notices['info'] ?? null);
        self::assertSame([], $result->drafts);
        self::assertSame([], $result->history);
    }

    public function testRejectedPostReturnsBeforeOpeningStorage(): void
    {
        $composer = new AnnouncementComposer(
            static fn (): PDO => self::fail('Rejected request tried to open Announcement storage'),
            static fn (): bool => self::fail('Rejected request tried to send mail'),
            static fn (string $token): ?string => $token === '' ? 'Invalid CSRF token' : null,
            static fn (): array => self::fail('Live request tried to load sample guests'),
        );

        $result = $composer->handle('POST', [], ['action' => 'send_blast'], false, self::DEFAULTS);

        self::assertInstanceOf(AnnouncementComposerRejection::class, $result);
        self::assertSame('Invalid CSRF token', $result->message);
    }

    public function testPreviewAndCheckedPanelUseTheSameGuestRows(): void
    {
        $database = new LocalMariaDb();
        try {
            // Each read simulates a new version of the same audience.
            $pdo = new class($database->dsn, $database->username, '') extends PDO {
                private int $reads = 0;

                public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
                {
                    if ($query === AnnouncementAudiences::sql('all_with_email')) {
                        $email = 'guest' . ++$this->reads . '@example.com';
                        return parent::query("SELECT 'Sample' AS first_name, 'Guest' AS last_name, '$email' AS email");
                    }
                    return parent::query($query, $fetchMode, ...$fetchModeArgs);
                }
            };
            $composer = new AnnouncementComposer(
                static fn (): PDO => $pdo,
                static fn (): bool => self::fail('Preview tried to send mail'),
                static fn (): ?string => null,
                static fn (): array => self::fail('Live request tried to load sample guests'),
            );

            $result = $composer->handle('POST', [], ['action' => 'preview'], false, self::DEFAULTS);

            self::assertInstanceOf(AnnouncementComposerView::class, $result);
            self::assertSame('guest1@example.com', $result->preview[0]['email'] ?? null);
            self::assertSame('guest1@example.com', $result->panels['all_with_email']['rows'][0]['recipient']['email'] ?? null);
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
