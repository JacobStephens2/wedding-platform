<?php

declare(strict_types=1);

namespace Wedding\Tests;

use PHPUnit\Framework\TestCase;

/**
 * Dietary text comes from guest RSVP input, so it must never be able to
 * break out of the tooltip `title` attribute on the seating pages.
 *
 * These pages are monoliths with no JS module seam, so the regression is
 * pinned at the rendering seam itself: server-rendered titles escape with
 * ENT_QUOTES, and client-rebuilt rows set the attribute through the DOM
 * (`element.title = ...`) instead of interpolating the value into an
 * innerHTML string, where escHtml() leaves quotes unescaped.
 */
final class SeatingDietaryTitleTest extends TestCase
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
    public function testServerRenderedDietaryTitlesEscapeQuotes(string $path): void
    {
        $source = (string) file_get_contents(dirname(__DIR__) . '/' . $path);

        self::assertStringContainsString(
            '<span title="<?php echo htmlspecialchars($guest[\'dietary\'], ENT_QUOTES, \'UTF-8\'); ?>"',
            $source,
            $path . ': guest dietary title must escape quotes',
        );
        self::assertStringContainsString(
            '<span title="<?php echo htmlspecialchars($guest[\'plus_one_dietary\'], ENT_QUOTES, \'UTF-8\'); ?>"',
            $source,
            $path . ': plus-one dietary title must escape quotes',
        );
        self::assertStringNotContainsString(
            '<span title="<?php echo htmlspecialchars($guest[\'dietary\']); ?>"',
            $source,
            $path . ': guest dietary title must not rely on default flags',
        );
        self::assertStringNotContainsString(
            '<span title="<?php echo htmlspecialchars($guest[\'plus_one_dietary\']); ?>"',
            $source,
            $path . ': plus-one dietary title must not rely on default flags',
        );
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('seatingPageProvider')]
    public function testClientRebuiltRowsSetDietaryTitleThroughTheDom(string $path): void
    {
        $source = (string) file_get_contents(dirname(__DIR__) . '/' . $path);

        // escHtml() escapes &, < and > for element content but not quotes,
        // so interpolating its result into title="..." lets a dietary value
        // such as `" onmouseover="alert(1)` break out of the attribute.
        self::assertStringNotContainsString(
            '\' <span title="\' + escHtml(info.dietary)',
            $source,
            $path . ': guest dietary must not be interpolated into a title attribute',
        );
        self::assertStringNotContainsString(
            '\' <span title="\' + escHtml(info.plus_one_dietary)',
            $source,
            $path . ': plus-one dietary must not be interpolated into a title attribute',
        );
        self::assertStringContainsString(
            'dietaryIconEl.title = info.dietary;',
            $source,
            $path . ': guest dietary title must be set through the DOM',
        );
        self::assertStringContainsString(
            'dietaryIconEl.title = info.plus_one_dietary;',
            $source,
            $path . ': plus-one dietary title must be set through the DOM',
        );
    }
}
