<?php

declare(strict_types=1);

namespace Wedding;

/**
 * A hover icon whose tooltip carries guest-supplied text, such as a
 * dietary note or an RSVP message.
 *
 * The tooltip text becomes an attribute value, so it is escaped with
 * ENT_QUOTES: a value holding a quote must not be able to end the
 * attribute and add new attributes to the span.
 */
final class TooltipIcon
{
    /** Render the icon span, treating both arguments as plain text. */
    public static function html(string $title, string $icon): string
    {
        return '<span title="' . htmlspecialchars($title, ENT_QUOTES, 'UTF-8') . '" style="cursor:help;">'
            . htmlspecialchars($icon, ENT_QUOTES, 'UTF-8') . '</span>';
    }
}
