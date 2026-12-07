<?php

declare(strict_types=1);

namespace WorkLog\System;

final readonly class ShellCommandRunner implements CommandRunner
{
    public function run(string $command): CommandResult
    {
        $lines = [];
        $exitCode = 0;
        exec($command, $lines, $exitCode);

        return new CommandResult($lines, $exitCode);
    }
}
