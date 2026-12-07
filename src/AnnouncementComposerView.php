<?php

declare(strict_types=1);

namespace Wedding;

/**
 * @phpstan-import-type Recipient from AnnouncementAudienceSelection
 * @phpstan-type Fields array{audience:string, subject:string, body:string, fromName:string,
 *     replyTo:string, testEmail:string, customRecipients:string, audienceName:string, draftId:?int}
 * @phpstan-type Draft array{id:int, audience:string, subject:string, updated_at:string}
 * @phpstan-type HistoryEntry array{id:int, audience:string, subject:string, body:string, body_is_html:int,
 *     reply_to:?string, recipient_count:int, sent_count:int, failed_count:int, failed_recipients:?string,
 *     custom_recipients:?string, sent_at:string}
 * @phpstan-type SavedAudience array{id:int, name:string, custom_recipients:string}
 * @phpstan-type Panel array{rows:list<array{recipient:Recipient, checked:bool}>, showMarker:bool,
 *     isCustom:bool, emailsCsv:string}
 */
final readonly class AnnouncementComposerView
{
    /**
     * @param Fields $fields
     * @param array<string, array{label:string, count:?int}> $guestOptions
     * @param array<string, array{saved:SavedAudience, count:int}> $savedOptions
     * @param array<string, Panel> $panels
     * @param list<array{draft:Draft, audienceLabel:string, isCurrent:bool}> $drafts
     * @param list<array{blast:HistoryEntry, audienceLabel:string, customRecipientCount:int}> $history
     * @param ?list<Recipient> $preview
     * @param array{error?:string, success?:string, info?:string} $notices
     */
    public function __construct(
        public array $fields,
        public array $guestOptions,
        public array $savedOptions,
        public array $panels,
        public int $customRecipientCount,
        public bool $isCustomAudience,
        public ?string $activeSavedAudienceName,
        public array $drafts,
        public array $history,
        public ?array $preview,
        public array $notices,
    ) {
    }
}
