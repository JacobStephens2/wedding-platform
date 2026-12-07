<?php

declare(strict_types=1);

namespace Wedding;

final readonly class AnnouncementComposerRejection
{
    public function __construct(public string $message)
    {
    }
}
