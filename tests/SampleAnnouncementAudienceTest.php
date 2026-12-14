<?php

declare(strict_types=1);

namespace Wedding\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Wedding\AnnouncementAudiences;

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
        $rows = AnnouncementAudiences::fromSample(\getSampleGuestRecords(...))->guestRows($audience);

        self::assertSame($expectedEmails, array_column($rows, 'email'));
        foreach ($rows as $row) {
            self::assertSame(['first_name', 'last_name', 'email'], array_keys($row));
        }
    }

    public function testSampleAudienceRowsCarrySampleNames(): void
    {
        self::assertSame([
            ['first_name' => 'Ava', 'last_name' => 'Nguyen', 'email' => 'ava.nguyen@example.test'],
        ], AnnouncementAudiences::fromSample(\getSampleGuestRecords(...))->guestRows('rsvp_no'));
    }

    public function testNonGuestAudiencesDoNotLoadSampleRecords(): void
    {
        $audiences = AnnouncementAudiences::fromSample(
            static fn (): array => self::fail('Non-guest audience loaded sample records'),
        );

        foreach (['custom', 'custom_1', 'unknown'] as $audience) {
            self::assertSame([], $audiences->guestRows($audience));
        }
    }

    public function testSampleRowsKeepPhpOrderingAndExactSourceValues(): void
    {
        $audiences = AnnouncementAudiences::fromSample(static fn (): array => [
            ['first_name' => 'z', 'last_name' => 'B', 'email' => ' '],
            ['first_name' => 'Zoë', 'last_name' => 'a', 'email' => 'same@example.test', 'attending' => 'YES'],
            ['first_name' => 'Al', 'last_name' => 'B', 'email' => 'Same@example.test', 'attending' => 'yes'],
            ['first_name' => ' Unlisted ', 'last_name' => null, 'email' => 'u@example.test', 'rehearsal_invited' => '1'],
            ['first_name' => 'Skipped', 'last_name' => 'B', 'email' => '', 'attending' => 'yes'],
        ]);

        self::assertSame([
            ['first_name' => ' Unlisted ', 'last_name' => null, 'email' => 'u@example.test'],
            ['first_name' => 'Al', 'last_name' => 'B', 'email' => 'Same@example.test'],
            ['first_name' => 'z', 'last_name' => 'B', 'email' => ' '],
            ['first_name' => 'Zoë', 'last_name' => 'a', 'email' => 'same@example.test'],
        ], $audiences->guestRows('all_with_email'));
        self::assertSame(['Same@example.test'], array_column($audiences->guestRows('rsvp_yes'), 'email'));
        self::assertSame(['u@example.test'], array_column($audiences->guestRows('rehearsal_invited'), 'email'));
    }

    public function testSampleRecordLoadCanBeRetriedAndIsReusedAcrossAudiences(): void
    {
        $loads = 0;
        $audiences = AnnouncementAudiences::fromSample(static function () use (&$loads): array {
            if (++$loads === 1) {
                throw new RuntimeException('Sample guests unavailable');
            }
            return [['first_name' => 'Sample', 'last_name' => 'Guest', 'email' => 'guest@example.test']];
        });

        try {
            $audiences->guestRows('rsvp_yes');
            self::fail('Guest read should propagate the sample provider failure');
        } catch (RuntimeException $error) {
            self::assertSame('Sample guests unavailable', $error->getMessage());
        }
        self::assertSame([], $audiences->guestRows('rsvp_yes'));
        self::assertSame(['guest@example.test'], array_column($audiences->guestRows('all_with_email'), 'email'));
        self::assertSame(2, $loads);
    }
}
