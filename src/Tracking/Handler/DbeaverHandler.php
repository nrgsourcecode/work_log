<?php

declare(strict_types=1);

namespace WorkLog\Tracking\Handler;

use WorkLog\Tracking\WindowDetails;

final readonly class DbeaverHandler implements WindowHandler
{
    public function supports(string $applicationPath): bool
    {
        return str_contains($applicationPath, 'dbeaver');
    }

    public function handle(WindowDetails $details): void
    {
        $dashPosition = strpos((string) $details->windowTitle, ' - ');
        if (!$dashPosition) {
            return;
        }

        // Drops the version number, so the title stays the same across DBeaver updates.
        $details->windowTitle = 'DBeaver' . substr($details->windowTitle, $dashPosition);
    }
}
