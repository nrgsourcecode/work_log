<?php

declare(strict_types=1);

namespace WorkLog\Tracking\Handler;

use WorkLog\Tracking\WindowDetails;

/**
 * VS Code and Cursor, set up to start the window title with the path of the open file.
 */
final readonly class CodeHandler implements WindowHandler
{
    private const TITLE_SEPARATOR = ' • ';

    public function supports(string $applicationPath): bool
    {
        return str_contains($applicationPath, 'code/code') || str_contains($applicationPath, 'mount_Cursor');
    }

    public function handle(WindowDetails $details): void
    {
        $details->filePath = explode(self::TITLE_SEPARATOR, (string) $details->windowTitle)[0];
    }
}
