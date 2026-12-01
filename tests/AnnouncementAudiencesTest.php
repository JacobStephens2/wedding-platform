<?php

declare(strict_types=1);

namespace Wedding\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Wedding\AnnouncementAudiences;

final class AnnouncementAudiencesTest extends TestCase
{
    /** @return array<string, array{string, string}> */
    public static function guestAudienceSql(): array
    {
        return [
            'all with email' => ['all_with_email',
                "SELECT first_name, last_name, email FROM guests WHERE email IS NOT NULL AND email != '' ORDER BY last_name, first_name"],
            'rsvp yes' => ['rsvp_yes',
                "SELECT first_name, last_name, email FROM guests WHERE email IS NOT NULL AND email != '' AND attending = 'yes' ORDER BY last_name, first_name"],
            'attending ceremony' => ['attending_ceremony',
                "SELECT first_name, last_name, email FROM guests WHERE email IS NOT NULL AND email != '' AND ceremony_attending = 'yes' ORDER BY last_name, first_name"],
            'attending reception' => ['attending_reception',
                "SELECT first_name, last_name, email FROM guests WHERE email IS NOT NULL AND email != '' AND reception_attending = 'yes' ORDER BY last_name, first_name"],
            'rsvp no' => ['rsvp_no',
                "SELECT first_name, last_name, email FROM guests WHERE email IS NOT NULL AND email != '' AND attending = 'no' ORDER BY last_name, first_name"],
            'no response' => ['no_response',
                "SELECT first_name, last_name, email FROM guests WHERE email IS NOT NULL AND email != '' AND attending IS NULL ORDER BY last_name, first_name"],
            'rehearsal invited' => ['rehearsal_invited',
                "SELECT first_name, last_name, email FROM guests WHERE email IS NOT NULL AND email != '' AND rehearsal_invited = 1 ORDER BY last_name, first_name"],
        ];
    }

    #[DataProvider('guestAudienceSql')]
    public function testGuestAudienceSqlMatchesTheComposerQueries(string $audience, string $expectedSql): void
    {
        self::assertSame($expectedSql, AnnouncementAudiences::sql($audience));
    }

    public function testEveryGuestLabelHasCriteriaAndSql(): void
    {
        foreach (array_keys(AnnouncementAudiences::GUEST_LABELS) as $audience) {
            self::assertTrue(AnnouncementAudiences::isGuestAudience($audience), $audience);
            self::assertNotNull(AnnouncementAudiences::criteria($audience), $audience);
            self::assertNotNull(AnnouncementAudiences::sql($audience), $audience);
        }
    }

    public function testCustomAndUnknownAudiencesAreNotGuestAudiences(): void
    {
        foreach (['custom', 'custom_1', 'not_an_audience'] as $audience) {
            self::assertFalse(AnnouncementAudiences::isGuestAudience($audience), $audience);
            self::assertNull(AnnouncementAudiences::criteria($audience), $audience);
            self::assertNull(AnnouncementAudiences::sql($audience), $audience);
        }
    }
}
