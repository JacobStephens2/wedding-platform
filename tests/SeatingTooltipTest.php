<?php

declare(strict_types=1);

namespace Wedding\Tests;

use PHPUnit\Framework\TestCase;

/**
 * Guest dietary and message text reaches tooltip `title` attributes on the
 * seating pages in two rendering paths: server-rendered rows and rows
 * rebuilt in the browser after a seating change.
 *
 * TooltipIconTest covers the server renderer's behaviour. This test pins
 * the routing around it: both pages send every guest tooltip through that
 * renderer, and the browser row builders call the in-page tooltipIcon
 * helper, which assigns the DOM title property. The banned shapes below
 * interpolate escHtml output into a title="..." string; escHtml escapes
 * element content but not quotes, so a guest value could end the attribute
 * and add its own attributes. The negative assertions are the invariant,
 * because the pages have no JavaScript test runner.
 */
final class SeatingTooltipTest extends TestCase
{
    /**
     * @return array<string, array{0: string}>
     */
    public static function seatingPageProvider(): array
    {
        return [
            'seating chart' => ['public/admin-seating.php'],
            'rehearsal seating' => ['public/admin-rehearsal-seating.php'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('seatingPageProvider')]
    public function testGuestTooltipsUseTheSafeRenderers(string $path): void
    {
        $source = (string) file_get_contents(dirname(__DIR__) . '/' . $path);

        foreach (['dietary', 'plus_one_dietary', 'message'] as $field) {
            self::assertStringNotContainsString(
                "' <span title=\"' + escHtml(info.{$field})",
                $source,
                "{$path}: {$field} must not be interpolated into a title attribute in JS",
            );
            self::assertStringNotContainsString(
                "<span title=\"<?php echo htmlspecialchars(\$guest['{$field}']",
                $source,
                "{$path}: {$field} must not be interpolated into a title attribute in PHP",
            );
            self::assertStringContainsString(
                "tooltipIcon(info.{$field},",
                $source,
                "{$path}: rebuilt rows must set the {$field} tooltip through the DOM helper",
            );
        }

        // Server-rendered guest, message and plus-one dietary tooltips.
        self::assertSame(
            3,
            substr_count($source, 'TooltipIcon::html('),
            $path . ': server-rendered tooltips must go through TooltipIcon',
        );
    }
}
