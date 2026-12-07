<?php

declare(strict_types=1);

namespace WorkLog\System;

final readonly class CommandResult
{
    /**
     * @param list<string> $lines
     */
    public function __construct(public array $lines, public int $exitCode)
    {
    }

    public function succeeded(): bool
    {
        return $this->exitCode === 0;
    }

    public function output(): string
    {
        return implode("\n", $this->lines);
    }

    public function lastLine(): string
    {
        return $this->lines === [] ? '' : $this->lines[array_key_last($this->lines)];
    }
}
