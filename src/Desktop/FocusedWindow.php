<?php

declare(strict_types=1);

namespace WorkLog\Desktop;

final readonly class FocusedWindow
{
    public function __construct(public int $processId, public string $title)
    {
    }
}
