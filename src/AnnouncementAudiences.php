<?php

declare(strict_types=1);

namespace Wedding;

use Closure;
use PDO;
use RuntimeException;

/**
 * The guest audiences an Announcement can target. Create a fresh reader for each request.
 *
 * @phpstan-type Criterion array{'attending'|'ceremony_attending'|'reception_attending'|'rehearsal_invited', string|int|null}
 * @phpstan-type Definition array{label: string, criteria: list<Criterion>}
 * @phpstan-type GuestRow array{first_name: string, last_name: ?string, email: string}
 * @phpstan-type SampleGuest array{first_name: string, last_name: ?string, email: string,
 *     attending?: ?string, ceremony_attending?: ?string, reception_attending?: ?string,
 *     rehearsal_invited?: string|int|null, ...}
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

    /** @var array<string, list<GuestRow>> */
    private array $rowsByAudience = [];

    /** @param Closure(list<Criterion>):list<GuestRow> $read */
    private function __construct(private readonly Closure $read)
    {
    }

    /** @param Closure():PDO $connect */
    public static function fromLive(Closure $connect): self
    {
        return new self(static fn (array $criteria): array => self::readLiveRows($connect(), $criteria));
    }

    /** @param Closure():list<SampleGuest> $loadGuests */
    public static function fromSample(Closure $loadGuests): self
    {
        $guests = null;
        return new self(static function (array $criteria) use ($loadGuests, &$guests): array {
            $guests ??= $loadGuests();
            return self::readSampleRows($guests, $criteria);
        });
    }

    /** @return array<string, string> */
    public static function guestLabels(): array
    {
        return array_map(static fn (array $definition): string => $definition['label'], self::DEFINITIONS);
    }

    /**
     * Return guest rows in the source's last-name, then first-name order, including duplicate addresses.
     * Each reader reuses the first successful result per audience, including an empty result.
     * Failed reads propagate and may be retried. Non-guest keys return no rows without loading a source.
     *
     * @return list<GuestRow>
     */
    public function guestRows(string $audience): array
    {
        if (!isset(self::DEFINITIONS[$audience])) {
            return [];
        }
        return $this->rowsByAudience[$audience] ??= ($this->read)(self::DEFINITIONS[$audience]['criteria']);
    }

    /**
     * @param list<Criterion> $criteria
     * @return list<GuestRow>
     */
    private static function readLiveRows(PDO $pdo, array $criteria): array
    {
        $where = "email IS NOT NULL AND email != ''";
        foreach ($criteria as [$field, $value]) {
            // Fields and values come only from DEFINITIONS above, never from request input.
            $where .= match (true) {
                $value === null => " AND $field IS NULL",
                is_int($value) => " AND $field = $value",
                default => " AND $field = '$value'",
            };
        }
        $statement = $pdo->query("SELECT first_name, last_name, email FROM guests WHERE $where ORDER BY last_name, first_name");
        if ($statement === false) {
            $details = $pdo->errorInfo()[2] ?? null;
            throw new RuntimeException(is_string($details) ? $details : 'Could not read Announcement data');
        }
        /** @var list<GuestRow> $rows */
        $rows = $statement->fetchAll(PDO::FETCH_ASSOC);
        return $rows;
    }

    /**
     * @param list<SampleGuest> $guests
     * @param list<Criterion> $criteria
     * @return list<GuestRow>
     */
    private static function readSampleRows(array $guests, array $criteria): array
    {
        $rows = [];
        foreach ($guests as $guest) {
            if ($guest['email'] === '' || !self::matchesSampleCriteria($guest, $criteria)) {
                continue;
            }
            $rows[] = [
                'first_name' => $guest['first_name'],
                'last_name' => $guest['last_name'],
                'email' => $guest['email'],
            ];
        }
        usort($rows, static fn (array $a, array $b): int =>
            ($a['last_name'] <=> $b['last_name']) ?: ($a['first_name'] <=> $b['first_name']));
        return $rows;
    }

    /**
     * @param SampleGuest $guest
     * @param list<Criterion> $criteria
     */
    private static function matchesSampleCriteria(array $guest, array $criteria): bool
    {
        foreach ($criteria as [$field, $value]) {
            $actual = $guest[$field] ?? null;
            if ($value === null ? $actual !== null : (string) $actual !== (string) $value) {
                return false;
            }
        }
        return true;
    }
}
