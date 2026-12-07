<?php

declare(strict_types=1);

namespace WorkLog\Tracking;

final readonly class ActiveWindow
{
    public function __construct(public WindowDetails $details, public string $applicationPath = '')
    {
    }
}
