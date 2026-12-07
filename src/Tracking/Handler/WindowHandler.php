<?php

declare(strict_types=1);

namespace WorkLog\Tracking\Handler;

use WorkLog\Tracking\WindowDetails;

/**
 * Knows how to get more out of the windows of one application than their title.
 */
interface WindowHandler
{
    public function supports(string $applicationPath): bool;

    public function handle(WindowDetails $details): void;
}
