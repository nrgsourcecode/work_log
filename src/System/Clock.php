<?php

declare(strict_types=1);

namespace WorkLog\System;

interface Clock
{
    /**
     * @return float seconds since the epoch, as the system clock says - which root can set to anything
     */
    public function wallTime(): float;

    /**
     * @return float seconds since boot, including time spent suspended - which cannot be set
     */
    public function uptime(): float;

    /**
     * @return string an id that changes with every boot: 32 hex digits, as the system log writes it (_BOOT_ID)
     */
    public function bootId(): string;

    /**
     * @return bool whether NTP has synchronized the system clock
     */
    public function isSynchronized(): bool;
}
