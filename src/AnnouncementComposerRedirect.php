<?php

declare(strict_types=1);

namespace Wedding;

final readonly class AnnouncementComposerRedirect
{
    /** @param array<string, int|string> $query */
    public function __construct(public array $query)
    {
    }
}
