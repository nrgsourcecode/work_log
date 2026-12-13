<?php

declare(strict_types=1);

namespace WorkLog\BootHistory;

/**
 * When the power button was pressed for one boot, before it is recorded.
 */
final readonly class MeasuredBoot
{
    /**
     * @param float $pressedAt seconds since the epoch
     * @param ?int $firmwareMs how long the firmware and the boot loader ran before Linux started; null when unknown
     * @param bool $confirmed whether NTP had checked the clock the time was worked out from
     * @param bool $startLost whether the system log no longer holds the start of the boot: then $pressedAt is only
     *     the first entry it still has, and the boot really started at some time before that
     * @param bool $archived whether this comes from the boot archive: the system log no longer holds the boot's start
     */
    public function __construct(
        public string $bootId,
        public float $pressedAt,
        public ?int $firmwareMs,
        public bool $confirmed,
        public bool $startLost = false,
        public bool $archived = false,
    ) {
    }
}
