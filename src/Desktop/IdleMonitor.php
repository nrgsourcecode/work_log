<?php

declare(strict_types=1);

namespace WorkLog\Desktop;

use WorkLog\Logging\ErrorReporter;
use WorkLog\System\CommandRunner;

final readonly class IdleMonitor
{
    private const COMMAND = 'gdbus call --session --dest org.gnome.Mutter.IdleMonitor --object-path /org/gnome/Mutter/IdleMonitor/Core --method org.gnome.Mutter.IdleMonitor.GetIdletime 2>/dev/null';

    public function __construct(private CommandRunner $shell, private ErrorReporter $errors)
    {
    }

    public function idleSeconds(): float
    {
        $result = $this->shell->run(self::COMMAND);
        if (!$result->succeeded()) {
            return 0;
        }

        $output = $result->output();
        if (strlen($output) < 5) {
            $this->errors->report("Idle time command output too short $output");
            return 0;
        }

        // The output looks like (uint64 1234,) - the number is in milliseconds.
        return (float) substr($output, 8, -2) / 1000;
    }
}
