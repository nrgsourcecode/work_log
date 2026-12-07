<?php

declare(strict_types=1);

namespace WorkLog\Logging;

use WorkLog\Config\SettingsFile;

final readonly class Logger
{
    public function __construct(private SettingsFile $settingsFile, private string $logFilePath)
    {
    }

    public function log(string $name, array|string $value, bool $force = false): void
    {
        if (!$force && !$this->settingsFile->load()->loggingEnabled()) {
            return;
        }

        $output = is_array($value) ? json_encode($value) : $value;
        file_put_contents($this->logFilePath, "\n\n" . date('Y-m-d H:i:s') . "\n\$$name:\n$output", FILE_APPEND);
    }
}
