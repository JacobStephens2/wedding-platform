<?php

declare(strict_types=1);

namespace Wedding;

/**
 * The guest audiences an Announcement can target. One definition per
 * audience drives both the database query and the sample-mode filter, so
 * adding or changing an audience happens here only.
 *
 * @phpstan-type Criterion array{string, string|int|null}
 */
final class AnnouncementAudiences
{
    /** @var array<string, string> */
    public const array GUEST_LABELS = [
        'all_with_email' => 'All invited guests with email',
        'rsvp_yes' => "RSVP'd Yes (any event)",
        'attending_ceremony' => 'Attending Ceremony',
        'attending_reception' => 'Attending Reception',
        'rsvp_no' => "RSVP'd No",
        'no_response' => 'No RSVP response yet',
        'rehearsal_invited' => 'Rehearsal-invited guests',
    ];

    /** @var array<string, list<Criterion>> Guest field and expected value; a null value means the field is unset. */
    private const array CRITERIA = [
        'all_with_email' => [],
        'rsvp_yes' => [['attending', 'yes']],
        'attending_ceremony' => [['ceremony_attending', 'yes']],
        'attending_reception' => [['reception_attending', 'yes']],
        'rsvp_no' => [['attending', 'no']],
        'no_response' => [['attending', null]],
        'rehearsal_invited' => [['rehearsal_invited', 1]],
    ];

    public static function isGuestAudience(string $audience): bool
    {
        return array_key_exists($audience, self::CRITERIA);
    }

    /** @return list<Criterion>|null Null when $audience is not a guest audience */
    public static function criteria(string $audience): ?array
    {
        return self::CRITERIA[$audience] ?? null;
    }

    /** Guests with an email on file matching $audience, in name order; null for non-guest audiences. */
    public static function sql(string $audience): ?string
    {
        $criteria = self::criteria($audience);
        if ($criteria === null) {
            return null;
        }
        $where = "email IS NOT NULL AND email != ''";
        foreach ($criteria as [$field, $value]) {
            // Fields and values come only from CRITERIA above, never from request input.
            $where .= match (true) {
                $value === null => " AND $field IS NULL",
                is_int($value) => " AND $field = $value",
                default => " AND $field = '$value'",
            };
        }
        return "SELECT first_name, last_name, email FROM guests WHERE $where ORDER BY last_name, first_name";
    }
}
