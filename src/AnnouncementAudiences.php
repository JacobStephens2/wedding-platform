<?php

declare(strict_types=1);

namespace Wedding;

/**
 * The guest audiences an Announcement can target. One definition per
 * audience drives both the database query and the sample-mode filter, so
 * adding or changing an audience happens here only.
 *
 * @phpstan-type Criterion array{string, string|int|null}
 * @phpstan-type Definition array{label: string, criteria: list<Criterion>}
 */
final class AnnouncementAudiences
{
    /** @var array<string, Definition> Criteria are guest fields and expected values; a null value means the field is unset. */
    private const array DEFINITIONS = [
        'all_with_email' => ['label' => 'All invited guests with email', 'criteria' => []],
        'rsvp_yes' => ['label' => "RSVP'd Yes (any event)", 'criteria' => [['attending', 'yes']]],
        'attending_ceremony' => ['label' => 'Attending Ceremony', 'criteria' => [['ceremony_attending', 'yes']]],
        'attending_reception' => ['label' => 'Attending Reception', 'criteria' => [['reception_attending', 'yes']]],
        'rsvp_no' => ['label' => "RSVP'd No", 'criteria' => [['attending', 'no']]],
        'no_response' => ['label' => 'No RSVP response yet', 'criteria' => [['attending', null]]],
        'rehearsal_invited' => ['label' => 'Rehearsal-invited guests', 'criteria' => [['rehearsal_invited', 1]]],
    ];

    /** @return array<string, string> */
    public static function guestLabels(): array
    {
        return array_map(static fn (array $definition): string => $definition['label'], self::DEFINITIONS);
    }

    /** @return list<Criterion>|null Null when $audience is not a guest audience */
    public static function criteria(string $audience): ?array
    {
        return self::DEFINITIONS[$audience]['criteria'] ?? null;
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
            // Fields and values come only from DEFINITIONS above, never from request input.
            $where .= match (true) {
                $value === null => " AND $field IS NULL",
                is_int($value) => " AND $field = $value",
                default => " AND $field = '$value'",
            };
        }
        return "SELECT first_name, last_name, email FROM guests WHERE $where ORDER BY last_name, first_name";
    }
}
