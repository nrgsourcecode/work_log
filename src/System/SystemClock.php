<?php

declare(strict_types=1);

namespace WorkLog\System;

final readonly class SystemClock implements Clock
{
    public function __construct(private CommandRunner $shell)
    {
    }

    public function wallTime(): float
    {
        return microtime(true);
    }

    public function uptime(): float
    {
        return (float) explode(' ', (string) file_get_contents('/proc/uptime'))[0];
    }

    public function bootId(): string
    {
        // The kernel writes it as a UUID, with dashes; the system log without.
        return str_replace('-', '', trim((string) file_get_contents('/proc/sys/kernel/random/boot_id')));
    }

    public function isSynchronized(): bool
    {
        return $this->shell->run('timedatectl show --property=NTPSynchronized --value 2>/dev/null')->lastLine() === 'yes';
    }
}
