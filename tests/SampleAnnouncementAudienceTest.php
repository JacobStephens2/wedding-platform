<?php

declare(strict_types=1);

namespace Wedding\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SampleAnnouncementAudienceTest extends TestCase
{
    protected function setUp(): void
    {
        require_once __DIR__ . '/../private/admin_sample.php';
    }

    /** @return array<string, array{string, list<string>}> */
    public static function sampleAudiences(): array
    {
        return [
            'all with email' => ['all_with_email', [
                'olivia.bennett@example.test',
                'lucas.harper@example.test',
                'ella.morales@example.test',
                'ava.nguyen@example.test',
                'noah.patel@example.test',
                'marcus.reed@example.test',
            ]],
            'rsvp yes' => ['rsvp_yes', [
                'olivia.bennett@example.test',
                'ella.morales@example.test',
                'marcus.reed@example.test',
            ]],
            'attending ceremony' => ['attending_ceremony', [
                'olivia.bennett@example.test',
                'ella.morales@example.test',
                'marcus.reed@example.test',
            ]],
            'attending reception' => ['attending_reception', [
                'olivia.bennett@example.test',
                'ella.morales@example.test',
            ]],
            'rsvp no' => ['rsvp_no', ['ava.nguyen@example.test']],
            'no response' => ['no_response', [
                'lucas.harper@example.test',
                'noah.patel@example.test',
            ]],
            'rehearsal invited' => ['rehearsal_invited', [
                'olivia.bennett@example.test',
                'noah.patel@example.test',
            ]],
            'custom' => ['custom', []],
            'saved custom' => ['custom_1', []],
            'unknown' => ['not_an_audience', []],
        ];
    }

    /** @param list<string> $expectedEmails */
    #[DataProvider('sampleAudiences')]
    public function testSampleAudienceRowsMirrorGuestAudiencesInNameOrder(string $audience, array $expectedEmails): void
    {
        $rows = getSampleAnnouncementAudienceRows($audience);

        self::assertSame($expectedEmails, array_column($rows, 'email'));
        foreach ($rows as $row) {
            self::assertSame(['first_name', 'last_name', 'email'], array_keys($row));
        }
    }

    public function testSampleAudienceRowsCarrySampleNames(): void
    {
        self::assertSame([
            ['first_name' => 'Ava', 'last_name' => 'Nguyen', 'email' => 'ava.nguyen@example.test'],
        ], getSampleAnnouncementAudienceRows('rsvp_no'));
    }
}
