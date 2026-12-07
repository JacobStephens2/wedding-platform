<?php

declare(strict_types=1);

namespace Wedding\Tests;

use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Wedding\AnnouncementComposer;
use Wedding\AnnouncementComposerRejection;
use Wedding\AnnouncementComposerView;

final class AnnouncementComposerTest extends TestCase
{
    private const DEFAULTS = ['subject' => 'Default subject', 'body' => 'Default body', 'fromName' => 'Sample Couple'];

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
        );

        $result = $composer->handle('POST', [], ['action' => 'send_blast'], false, self::DEFAULTS);

        self::assertInstanceOf(AnnouncementComposerRejection::class, $result);
        self::assertSame('Invalid CSRF token', $result->message);
    }
}
