<?php

declare(strict_types=1);

namespace Wedding;

/**
 * @phpstan-import-type Recipient from AnnouncementAudienceSelection
 * @phpstan-type Fields array{audience:string, subject:string, body:string, fromName:string,
 *     replyTo:string, testEmail:string, customRecipients:string, audienceName:string, draftId:?int}
 * @phpstan-type Draft array{id:int, audience:string, subject:string, updated_at:string}
 * @phpstan-type HistoryEntry array{sentAt:string, audienceLabel:string, subject:string, body:string,
 *     bodyIsHtml:bool, replyTo:?string, recipientCount:int, sentCount:int, failedCount:int,
 *     failedRecipients:string, customRecipients:string, customRecipientCount:int}
 * @phpstan-type Panel array{rows:list<array{recipient:Recipient, checked:bool}>, showMarker:bool,
 *     isCustom:bool, emailsCsv:string}
 */
final readonly class AnnouncementComposerView
{
    /**
     * @param Fields $fields
     * @param array<string, array{label:string, count:?int}> $guestOptions
     * @param array<string, array{id:int, name:string, customRecipients:string, count:int}> $savedOptions
     * @param array<string, Panel> $panels
     * @param list<array{draft:Draft, audienceLabel:string, isCurrent:bool}> $drafts
     * @param list<HistoryEntry> $history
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
        public ?string $unavailableAudience,
        public array $drafts,
        public array $history,
        public ?array $preview,
        public array $notices,
    ) {
    }
}
