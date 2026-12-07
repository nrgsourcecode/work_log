<?php

declare(strict_types=1);

namespace WorkLog\System;

final readonly class ProcessList
{
    private const PROCESS_ID_COLUMN = 1;
    private const COMMAND_COLUMN = 10;

    public function __construct(private CommandRunner $shell)
    {
    }

    public function executablePath(int $processId): ?string
    {
        foreach ($this->shell->run("ps aux | grep $processId")->lines as $line) {
            $columns = explode(' ', (string) preg_replace('!\s+!', ' ', $line));
            if (($columns[self::PROCESS_ID_COLUMN] ?? '') !== (string) $processId) {
                continue;
            }

            return $columns[self::COMMAND_COLUMN] ?? null;
        }

        return null;
    }
}
