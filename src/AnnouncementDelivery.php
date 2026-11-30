<?php

declare(strict_types=1);

namespace Wedding;

use Closure;
use Parsedown;
use PDO;
use RuntimeException;
use UnexpectedValueException;

/**
 * @phpstan-type Message array{subject:string, markdown:string, fromName:string, replyTo:?string}
 * @phpstan-type MailOptions array{isHtml:true, fromName:string, altBody:string}
 * @phpstan-import-type Recipient from AnnouncementAudienceSelection
 */
final class AnnouncementDelivery
{
    /** @param Closure(string, string, string, ?string, MailOptions):bool $sendMail */
    public function __construct(private readonly PDO $pdo, private readonly Closure $sendMail)
    {
    }

    /** @param Message $message */
    public function sendTest(array $message, string $email): bool
    {
        return $this->sendPersonalized($message, [
            'first_name' => 'Test',
            'last_name' => 'Recipient',
            'email' => $email,
        ], '[TEST] ');
    }

    /**
     * Attempts recipients in their resolved order. Mail exceptions propagate and
     * abort the send before history is written. History errors are logged.
     *
     * @param Message $message
     * @param list<Recipient> $recipients
     * @return array{sent:int, failed:int}
     */
    public function sendBulk(array $message, string $audience, array $recipients, string $customRecipients): array
    {
        $sent = 0;
        $failures = [];
        foreach ($recipients as $recipient) {
            if ($this->sendPersonalized($message, $recipient, '')) {
                $sent++;
            } else {
                $name = trim($recipient['first_name'] . ' ' . $recipient['last_name']);
                $failures[] = $name . ' <' . $recipient['email'] . '>';
            }
            usleep(150_000);
        }
        $failed = count($failures);

        try {
            $statement = $this->pdo->prepare(<<<'SQL'
                INSERT INTO email_blasts (audience, subject, body, body_is_html, reply_to,
                    recipient_count, sent_count, failed_count, failed_recipients, custom_recipients)
                VALUES (?, ?, ?, 0, ?, ?, ?, ?, ?, ?)
                SQL);
            $values = [
                $audience,
                $message['subject'],
                $message['markdown'],
                $message['replyTo'],
                count($recipients),
                $sent,
                $failed,
                $failures === [] ? null : implode("\n", $failures),
                trim($customRecipients) === '' ? null : $customRecipients,
            ];
            if ($statement === false || !$statement->execute($values)) {
                $details = ($statement ?: $this->pdo)->errorInfo()[2] ?? null;
                throw new RuntimeException(is_string($details) ? $details : 'Could not write Email history');
            }
        } catch (RuntimeException $error) {
            error_log('email_blasts log insert failed: ' . $error->getMessage());
        }

        return ['sent' => $sent, 'failed' => $failed];
    }

    /**
     * @param Message $message
     * @param Recipient $recipient
     */
    private function sendPersonalized(array $message, array $recipient, string $subjectPrefix): bool
    {
        $names = [trim($recipient['first_name']) ?: 'Friend', trim($recipient['last_name'] ?? '')];
        $subject = $subjectPrefix . $this->personalize($message['subject'], $names);
        $markdown = $this->personalize($message['markdown'], $names);

        $parsedown = new Parsedown();
        $parsedown->setSafeMode(true);
        $html = $parsedown->text($markdown);
        if (!is_string($html)) {
            throw new UnexpectedValueException('Parsedown did not return HTML text');
        }

        return ($this->sendMail)($recipient['email'], $subject, $html, $message['replyTo'], [
            'isHtml' => true,
            'fromName' => $message['fromName'],
            'altBody' => $markdown,
        ]);
    }

    /** @param array{string, string} $names */
    private function personalize(string $template, array $names): string
    {
        return str_replace(['{{first_name}}', '{{last_name}}'], $names, $template);
    }
}
