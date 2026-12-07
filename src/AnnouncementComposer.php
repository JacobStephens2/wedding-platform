<?php

declare(strict_types=1);

namespace Wedding;

use Closure;
use Exception;
use PDO;
use PDOStatement;
use RuntimeException;

/**
 * @phpstan-import-type Recipient from AnnouncementAudienceSelection
 * @phpstan-import-type MailOptions from AnnouncementDelivery
 * @phpstan-import-type Fields from AnnouncementComposerView
 * @phpstan-import-type Draft from AnnouncementComposerView
 * @phpstan-type SavedAudience array{id:int, name:string, custom_recipients:string}
 * @phpstan-type StoredDraft array{id:int, audience:string, subject:string, body:string, from_name:?string,
 *     reply_to:?string, included_emails:?string, custom_recipients?:?string, updated_at:string}
 * @phpstan-type StoredBlast array{audience:string, subject:string, body:string, body_is_html:int,
 *     reply_to:?string, recipient_count:int, sent_count:int, failed_count:int, failed_recipients:?string,
 *     custom_recipients:?string, sent_at:string}
 * @phpstan-type Action 'save_draft'|'delete_draft'|'save_audience'|'delete_saved_audience'|'preview'|'test_send'|'send_blast'
 * @phpstan-type Outcome array{error?:string, success?:string, info?:string, preview?:list<Recipient>}
 */
final class AnnouncementComposer
{
    private const FORM_ACTIONS = ['save_draft', 'delete_draft', 'save_audience', 'preview', 'test_send', 'send_blast'];
    private const FORM_FIELDS = [
        'audience', 'subject', 'body', 'from_name', 'reply_to', 'test_email', 'custom_recipients', 'audience_name', 'draft_id',
    ];

    private ?PDO $pdo = null;
    /** @var array<string, list<Recipient>> */
    private array $guestRows = [];

    /**
     * @param Closure():PDO $connect
     * @param Closure(string, string, string, ?string, MailOptions):bool $sendMail
     * @param Closure(string):?string $verifyRequest Returns the HTTP adapter's rejection message, if any.
     * @param Closure(string):list<Recipient> $sampleGuestRows
     */
    public function __construct(
        private readonly Closure $connect,
        private readonly Closure $sendMail,
        private readonly Closure $verifyRequest,
        private readonly Closure $sampleGuestRows,
    ) {
    }

    /**
     * Handle one authenticated request.
     *
     * @param array<string, mixed> $query
     * @param array<string, mixed> $form
     * @param array{subject:string, body:string, fromName:string} $defaults
     */
    public function handle(
        string $method,
        array $query,
        array $form,
        bool $sampleMode,
        array $defaults,
    ): AnnouncementComposerView|AnnouncementComposerRedirect|AnnouncementComposerRejection {
        $this->guestRows = [];
        $action = null;
        $deleteAudienceId = null;
        $notices = [];
        $input = [];
        if ($method === 'POST') {
            $submittedAction = $form['action'] ?? null;
            $deleteValue = $form['delete_audience_id'] ?? null;
            $submittedDelete = is_string($deleteValue) && ctype_digit($deleteValue);
            if (in_array($submittedAction, self::FORM_ACTIONS, true)) {
                $action = $submittedAction;
            } elseif ($submittedDelete) {
                $action = 'delete_saved_audience';
            }

            if ($action !== null) {
                $token = $form['csrf_token'] ?? null;
                $rejection = ($this->verifyRequest)(is_string($token) ? $token : '');
                if ($rejection !== null) {
                    return new AnnouncementComposerRejection($rejection);
                }
            }

            $malformed = array_key_exists('action', $form) && !is_string($submittedAction);
            $deleteAudienceId = self::positiveId($deleteValue);
            $hasDelete = array_key_exists('delete_audience_id', $form);
            $malformed = $malformed || ($hasDelete && $deleteAudienceId === null);
            foreach (self::FORM_FIELDS as $key) {
                if (is_string($form[$key] ?? null)) {
                    $input[$key] = $form[$key];
                } elseif (array_key_exists($key, $form)) {
                    $malformed = true;
                }
            }
            if (isset($input['draft_id']) && $input['draft_id'] !== '' && self::positiveId($input['draft_id']) === null) {
                $malformed = true;
            }
            if ($hasDelete && array_key_exists('action', $form)) {
                $notices['error'] = 'Choose one Announcement action.';
                $action = null;
            } elseif ($malformed) {
                $notices['error'] = 'Invalid Announcement form fields.';
                $action = null;
            }
        }

        $guestLabels = AnnouncementAudiences::guestLabels();
        $labels = $guestLabels;
        $saved = $sampleMode ? [] : $this->savedAudiences();
        foreach ($saved as $key => $savedAudience) {
            $labels[$key] = $savedAudience['name'];
        }
        $labels['custom'] = 'Custom recipients only';

        $draft = null;
        if ($method === 'GET') {
            $requestedAudience = $query['audience'] ?? null;
            if (is_string($requestedAudience) && isset($labels[$requestedAudience])) {
                $input['audience'] = $requestedAudience;
            }

            $requestedDraft = self::positiveId($query['draft'] ?? null);
            if (!$sampleMode && $requestedDraft !== null) {
                $draft = $this->loadDraft($requestedDraft);
            }
            if ($draft !== null) {
                $input = [
                    'audience' => $draft['audience'],
                    'subject' => $draft['subject'],
                    'body' => $draft['body'],
                    'from_name' => $draft['from_name'] ?? '',
                    'reply_to' => $draft['reply_to'] ?? '',
                    'custom_recipients' => $draft['custom_recipients'] ?? '',
                ];
                $notices['info'] = 'Loaded draft from ' . date('M j, Y g:i a', (int) strtotime($draft['updated_at'])) . '.';
            }
            $notices += self::redirectNotices($query);
        }

        $audience = $input['audience'] ?? 'all_with_email';
        $audienceAvailable = isset($labels[$audience]);
        $activeSavedAudience = $saved[$audience] ?? null;
        $customText = $input['custom_recipients'] ?? '';
        if ($method === 'GET' && $customText === '' && $activeSavedAudience !== null) {
            $customText = $activeSavedAudience['custom_recipients'];
        }
        $fields = [
            'audience' => $audience,
            'subject' => $input['subject'] ?? $defaults['subject'],
            'body' => $input['body'] ?? $defaults['body'],
            'fromName' => trim($input['from_name'] ?? '') ?: $defaults['fromName'],
            'replyTo' => trim($input['reply_to'] ?? ''),
            'testEmail' => trim($input['test_email'] ?? ''),
            'customRecipients' => $customText,
            'audienceName' => trim($input['audience_name'] ?? ''),
            'draftId' => $draft['id'] ?? self::positiveId($input['draft_id'] ?? null),
        ];
        $selection = new AnnouncementAudienceSelection(
            $audience,
            $method === 'POST' ? self::submittedFilters($form, $guestLabels) : [],
            $draft['included_emails'] ?? null,
            $customText,
        );

        $preview = null;
        if ($action !== null) {
            $outcome = $this->dispatch(
                $action, $sampleMode, $fields, $selection, $audienceAvailable,
                $activeSavedAudience['id'] ?? null, $deleteAudienceId,
            );
            if ($outcome instanceof AnnouncementComposerRedirect) {
                return $outcome;
            }
            $preview = $outcome['preview'] ?? null;
            unset($outcome['preview']);
            $notices += $outcome;
        }
        if (!isset($input['audience_name']) && $activeSavedAudience !== null) {
            $fields['audienceName'] = trim($activeSavedAudience['name']);
        }

        $guestOptions = [];
        $savedOptions = [];
        $panels = [];
        foreach ($labels as $key => $label) {
            $rowsAvailable = true;
            try {
                $rows = $this->guestRows($key, $sampleMode);
            } catch (Exception) {
                $rowsAvailable = false;
                $rows = [];
            }
            $panel = $selection->guestPanel($key, $rows);
            $isGuest = isset($guestLabels[$key]);
            $panels[$key] = [
                'rows' => $panel['rows'],
                'showMarker' => $isGuest && ($panel['rows'] !== [] || $panel['hasExplicitFilter']),
                'isCustom' => !$isGuest,
                'emailsCsv' => implode(', ', array_map(static fn (array $row): string => $row['recipient']['email'], $panel['rows'])),
            ];
            if ($isGuest) {
                $guestOptions[$key] = ['label' => $label, 'count' => $rowsAvailable ? count($panel['rows']) : null];
            } elseif (isset($saved[$key])) {
                $savedOptions[$key] = [
                    'id' => $saved[$key]['id'],
                    'name' => $saved[$key]['name'],
                    'customRecipients' => $saved[$key]['custom_recipients'],
                    'count' => AnnouncementAudienceSelection::countCustomRecipients($saved[$key]['custom_recipients']),
                ];
            }
        }

        $drafts = [];
        $history = [];
        if (!$sampleMode) {
            foreach ($this->recentDrafts() as $row) {
                $drafts[] = [
                    'draft' => $row,
                    'audienceLabel' => $labels[$row['audience']] ?? $row['audience'],
                    'isCurrent' => $row['id'] === $fields['draftId'],
                ];
            }
            foreach ($this->recentHistory() as $row) {
                $history[] = [
                    'sentAt' => $row['sent_at'],
                    'audienceLabel' => $labels[$row['audience']] ?? $row['audience'],
                    'subject' => $row['subject'],
                    'body' => $row['body'],
                    'bodyIsHtml' => (bool) $row['body_is_html'],
                    'replyTo' => $row['reply_to'],
                    'recipientCount' => $row['recipient_count'],
                    'sentCount' => $row['sent_count'],
                    'failedCount' => $row['failed_count'],
                    'failedRecipients' => trim($row['failed_recipients'] ?? ''),
                    'customRecipients' => trim($row['custom_recipients'] ?? ''),
                    'customRecipientCount' => AnnouncementAudienceSelection::countCustomRecipients($row['custom_recipients'] ?? ''),
                ];
            }
        }

        return new AnnouncementComposerView(
            $fields, $guestOptions, $savedOptions, $panels, $selection->customRecipientCount(),
            $audience === 'custom' || preg_match('/^custom_\d+$/', $audience) === 1,
            $activeSavedAudience['name'] ?? null, $audienceAvailable ? null : $audience,
            $drafts, $history, $preview, $notices,
        );
    }

    private function db(): PDO
    {
        return $this->pdo ??= ($this->connect)();
    }

    private static function positiveId(mixed $value): ?int
    {
        if (!is_string($value) || !ctype_digit($value)) {
            return null;
        }
        $id = (int) $value;
        return $id > 0 && (string) $id === ltrim($value, '0') ? $id : null;
    }

    /**
     * @param array<string, mixed> $form
     * @param array<string, string> $guestLabels
     * @return array<string, array<mixed>>
     */
    private static function submittedFilters(array $form, array $guestLabels): array
    {
        $markers = $form['included_recipients_submitted'] ?? null;
        $checkboxes = $form['included_recipients'] ?? null;
        $filters = [];
        foreach ($guestLabels as $key => $_) {
            if (is_array($markers) && !empty($markers[$key])) {
                $checked = is_array($checkboxes) ? ($checkboxes[$key] ?? null) : null;
                $filters[$key] = is_array($checked) ? $checked : [];
            }
        }
        return $filters;
    }

    /**
     * @param array<string, mixed> $query
     * @return array{success?:string}
     */
    private static function redirectNotices(array $query): array
    {
        foreach ([
            'draft_saved' => 'Draft saved.',
            'draft_deleted' => 'Draft deleted.',
            'audience_saved' => 'Audience saved.',
            'audience_deleted' => 'Audience deleted.',
        ] as $flag => $notice) {
            if (isset($query[$flag])) {
                return ['success' => $notice];
            }
        }
        return [];
    }

    /**
     * @param Action $action
     * @param Fields $fields
     * @return Outcome|AnnouncementComposerRedirect
     */
    private function dispatch(
        string $action,
        bool $sampleMode,
        array $fields,
        AnnouncementAudienceSelection $selection,
        bool $validAudience,
        ?int $savedAudienceId,
        ?int $deleteAudienceId,
    ): array|AnnouncementComposerRedirect {
        if (!$validAudience && $action !== 'delete_saved_audience' && $action !== 'save_audience') {
            return ['error' => 'Invalid audience selected.'];
        }
        if ($sampleMode && in_array($action, ['save_draft', 'delete_draft', 'save_audience', 'delete_saved_audience'], true)) {
            return [];
        }

        return match ($action) {
            'save_draft', 'delete_draft' => $this->changeDraft($action, $fields, $selection),
            'save_audience' => $this->saveAudience($fields, $savedAudienceId),
            'delete_saved_audience' => $this->deleteAudience($deleteAudienceId),
            'preview', 'test_send', 'send_blast' => $this->deliveryAction($action, $sampleMode, $fields, $selection),
        };
    }

    /**
     * @param 'save_draft'|'delete_draft' $action
     * @param Fields $fields
     * @return Outcome|AnnouncementComposerRedirect
     */
    private function changeDraft(
        string $action,
        array $fields,
        AnnouncementAudienceSelection $selection,
    ): array|AnnouncementComposerRedirect {
        try {
            $draftId = $fields['draftId'];
            if ($action === 'delete_draft') {
                if ($draftId !== null) {
                    $this->execute('DELETE FROM announcement_drafts WHERE id = ?', [$draftId]);
                }
                return new AnnouncementComposerRedirect(['draft_deleted' => 1]);
            }

            $values = [
                $fields['audience'], $fields['subject'], $fields['body'], $fields['fromName'],
                $fields['replyTo'] ?: null, $selection->draftFilter(),
                trim($fields['customRecipients']) !== '' ? $fields['customRecipients'] : null,
            ];
            if ($draftId !== null) {
                $this->execute(<<<'SQL'
                    UPDATE announcement_drafts
                    SET audience = ?, subject = ?, body = ?, from_name = ?, reply_to = ?,
                        included_emails = ?, custom_recipients = ?
                    WHERE id = ?
                    SQL, [...$values, $draftId]);
            } else {
                $this->execute(<<<'SQL'
                    INSERT INTO announcement_drafts (audience, subject, body, from_name, reply_to, included_emails, custom_recipients)
                    VALUES (?, ?, ?, ?, ?, ?, ?)
                    SQL, $values);
                $draftId = (int) $this->db()->lastInsertId();
            }
            return new AnnouncementComposerRedirect(['draft' => $draftId, 'draft_saved' => 1]);
        } catch (Exception $error) {
            return ['error' => 'Draft action failed: ' . $error->getMessage()];
        }
    }

    /**
     * @param Fields $fields
     * @return Outcome|AnnouncementComposerRedirect
     */
    private function saveAudience(array $fields, ?int $id): array|AnnouncementComposerRedirect
    {
        $name = $fields['audienceName'];
        $text = $fields['customRecipients'];
        if ($name === '') {
            return ['error' => 'Give the audience a name before saving.'];
        }
        if (trim($text) === '') {
            return ['error' => 'Type at least one email address before saving as an audience.'];
        }

        try {
            if ($id !== null) {
                $this->execute('UPDATE custom_audiences SET name = ?, custom_recipients = ? WHERE id = ?', [$name, $text, $id]);
            } else {
                $this->execute('INSERT INTO custom_audiences (name, custom_recipients) VALUES (?, ?)', [$name, $text]);
                $id = (int) $this->db()->lastInsertId();
            }
            return new AnnouncementComposerRedirect(['audience' => 'custom_' . $id, 'audience_saved' => 1]);
        } catch (Exception $error) {
            return ['error' => 'Audience save failed: ' . $error->getMessage()];
        }
    }

    /** @return Outcome|AnnouncementComposerRedirect */
    private function deleteAudience(?int $id): array|AnnouncementComposerRedirect
    {
        if ($id === null) {
            return ['error' => 'Invalid Announcement form fields.'];
        }
        try {
            $this->execute('DELETE FROM custom_audiences WHERE id = ?', [$id]);
            return new AnnouncementComposerRedirect(['audience_deleted' => 1]);
        } catch (Exception $error) {
            return ['error' => 'Audience delete failed: ' . $error->getMessage()];
        }
    }

    /**
     * @param 'preview'|'test_send'|'send_blast' $action
     * @param Fields $fields
     * @return Outcome
     */
    private function deliveryAction(
        string $action,
        bool $sampleMode,
        array $fields,
        AnnouncementAudienceSelection $selection,
    ): array {
        try {
            $recipients = $selection->resolveRecipients($this->guestRows($fields['audience'], $sampleMode));
            $count = count($recipients);
            if ($action === 'preview') {
                return [
                    'preview' => $recipients,
                    'info' => "Preview only — no email sent. $count recipient" . ($count === 1 ? '' : 's') . ' in this audience.',
                ];
            }
            if ($fields['subject'] === '' || $fields['body'] === '') {
                return ['error' => $action === 'test_send'
                    ? 'Subject and body are required for a test send.'
                    : 'Subject and body are required.'];
            }

            $message = [
                'subject' => $fields['subject'],
                'markdown' => $fields['body'],
                'fromName' => $fields['fromName'],
                'replyTo' => $fields['replyTo'] !== '' ? $fields['replyTo'] : null,
            ];
            if ($action === 'test_send') {
                $email = $fields['testEmail'];
                if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                    return ['error' => 'Provide a valid test email address.'];
                }
                if ($sampleMode) {
                    return ['info' => 'Sample mode — no test email actually sent.'];
                }
                $delivery = new AnnouncementDelivery($this->db(), $this->sendMail);
                return $delivery->sendTest($message, $email)
                    ? ['success' => 'Test email sent to ' . $email . '.']
                    : ['error' => 'Test send failed. Check server error log.'];
            }
            if ($count === 0) {
                return ['error' => 'No recipients in this audience — nothing to send.'];
            }
            if ($sampleMode) {
                return ['info' => "Sample mode — no emails actually sent. Would have sent $count."];
            }

            $delivery = new AnnouncementDelivery($this->db(), $this->sendMail);
            $previousTimeLimit = (int) ini_get('max_execution_time');
            $previousIgnoreAbort = (bool) ignore_user_abort(true);
            @set_time_limit(0);
            try {
                ['sent' => $sent, 'failed' => $failed] = $delivery->sendBulk(
                    $message, $fields['audience'], $recipients, $fields['customRecipients'],
                );
            } finally {
                @set_time_limit($previousTimeLimit);
                ignore_user_abort($previousIgnoreAbort);
            }
            if ($failed === 0) {
                return ['success' => "Sent to all $sent recipients."];
            }
            return ['success' => "Sent to $sent recipient" . ($sent === 1 ? '' : 's') .
                "; $failed failure" . ($failed === 1 ? '' : 's') . '.'];
        } catch (Exception $error) {
            return ['error' => 'Database error: ' . $error->getMessage()];
        }
    }

    /** @return list<Recipient> */
    private function guestRows(string $audience, bool $sampleMode): array
    {
        if (isset($this->guestRows[$audience])) {
            return $this->guestRows[$audience];
        }
        if ($sampleMode) {
            return $this->guestRows[$audience] = ($this->sampleGuestRows)($audience);
        }
        $sql = AnnouncementAudiences::sql($audience);
        /** @var list<Recipient> $rows */
        $rows = $sql === null ? [] : $this->query($sql)->fetchAll(PDO::FETCH_ASSOC);
        return $this->guestRows[$audience] = $rows;
    }

    /** @return array<string, SavedAudience> */
    private function savedAudiences(): array
    {
        try {
            /** @var list<SavedAudience> $rows */
            $rows = $this->query(<<<'SQL'
                SELECT id, name, custom_recipients, updated_at
                FROM custom_audiences
                ORDER BY name COLLATE utf8mb4_general_ci, id
                SQL)->fetchAll(PDO::FETCH_ASSOC);
        } catch (Exception) {
            return [];
        }
        $saved = [];
        foreach ($rows as $row) {
            $saved['custom_' . $row['id']] = $row;
        }
        return $saved;
    }

    /** @return ?StoredDraft */
    private function loadDraft(int $id): ?array
    {
        try {
            /** @var StoredDraft|false $draft */
            $draft = $this->execute('SELECT * FROM announcement_drafts WHERE id = ?', [$id])->fetch(PDO::FETCH_ASSOC);
            return $draft === false ? null : $draft;
        } catch (Exception) {
            return null;
        }
    }

    /** @return list<Draft> */
    private function recentDrafts(): array
    {
        try {
            /** @var list<Draft> $rows */
            $rows = $this->query(<<<'SQL'
                SELECT id, audience, subject, updated_at
                FROM announcement_drafts
                ORDER BY updated_at DESC
                LIMIT 20
                SQL)->fetchAll(PDO::FETCH_ASSOC);
            return $rows;
        } catch (Exception) {
            return [];
        }
    }

    /** @return list<StoredBlast> */
    private function recentHistory(): array
    {
        try {
            /** @var list<StoredBlast> $rows */
            $rows = $this->query(<<<'SQL'
                SELECT id, audience, subject, body, body_is_html, reply_to,
                       recipient_count, sent_count, failed_count, failed_recipients,
                       custom_recipients, sent_at
                FROM email_blasts
                ORDER BY sent_at DESC
                LIMIT 50
                SQL)->fetchAll(PDO::FETCH_ASSOC);
            return $rows;
        } catch (Exception) {
            return [];
        }
    }

    private function query(string $sql): PDOStatement
    {
        $pdo = $this->db();
        $statement = $pdo->query($sql);
        if ($statement === false) {
            $details = $pdo->errorInfo()[2] ?? null;
            throw new RuntimeException(is_string($details) ? $details : 'Could not read Announcement data');
        }
        return $statement;
    }

    /** @param list<int|string|null> $values */
    private function execute(string $sql, array $values): PDOStatement
    {
        $pdo = $this->db();
        $statement = $pdo->prepare($sql);
        if ($statement === false || !$statement->execute($values)) {
            $details = ($statement ?: $pdo)->errorInfo()[2] ?? null;
            throw new RuntimeException(is_string($details) ? $details : 'Could not execute Announcement statement');
        }
        return $statement;
    }
}
