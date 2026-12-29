<?php

declare(strict_types=1);

namespace Wedding\Tests;

use DOMDocument;
use DOMElement;
use PHPUnit\Framework\TestCase;
use Wedding\TooltipIcon;

final class TooltipIconTest extends TestCase
{
    public function testBenignTooltipRendersTitleAndIconAsText(): void
    {
        $span = $this->onlySpan(TooltipIcon::html('Vegetarian', '🍽'));

        self::assertSame('Vegetarian', $span->getAttribute('title'));
        self::assertSame('cursor:help;', $span->getAttribute('style'));
        self::assertSame('🍽', $span->textContent);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function breakoutTitleProvider(): array
    {
        return [
            'double quote adds a handler' => ['" onmouseover="alert(1)'],
            'tag injection' => ['x"><img src=x onerror="alert(1)">'],
            'single quote' => ["' onmouseover='alert(1)"],
            'markup and ampersand' => ['Fish & Chips <b>no nuts</b>'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('breakoutTitleProvider')]
    public function testGuestTextCannotBreakOutOfTheTitleAttribute(string $title): void
    {
        $span = $this->onlySpan(TooltipIcon::html($title, '🍽'));

        // The whole guest value survives as the attribute value, and the
        // span gains no attributes or elements from it.
        self::assertSame($title, $span->getAttribute('title'));
        $attributes = [];
        foreach ($span->attributes as $attribute) {
            $attributes[] = $attribute->nodeName;
        }
        sort($attributes);
        self::assertSame(['style', 'title'], $attributes);
        self::assertSame('🍽', $span->textContent);
        self::assertSame(0, $span->getElementsByTagName('*')->length);
    }

    private function onlySpan(string $html): DOMElement
    {
        $previous = libxml_use_internal_errors(true);
        try {
            $document = new DOMDocument();
            $loaded = $document->loadHTML(
                '<!DOCTYPE html><html><head><meta charset="UTF-8"></head><body>' . $html . '</body></html>',
            );
        } finally {
            libxml_use_internal_errors($previous);
        }
        self::assertTrue($loaded);
        $spans = $document->getElementsByTagName('span');
        self::assertCount(1, $spans);
        $span = $spans->item(0);
        self::assertInstanceOf(DOMElement::class, $span);
        return $span;
    }
}
