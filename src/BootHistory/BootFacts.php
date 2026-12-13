<?php

declare(strict_types=1);

namespace WorkLog\BootHistory;

/**
 * What the system log says about one boot, as tools/boot-analyzer reads it, and as the boot archive keeps it.
 *
 * Times are in microseconds: *RealtimeUsec and *AtUsec since the epoch, *MonotonicUsec and syncBoottimeUsec since
 * the boot started, the startup parts how long each took. The startup parts are what systemd's "Startup finished in
 * 7.966s (firmware) + 3.223s (loader) + ..." entry says, to the millisecond, as it writes them.
 */
final readonly class BootFacts
{
    /** The analyzer's JSON keys and the archive's columns, in this order. */
    public const FIELDS = [
        'boot_id',
        'first_entry_realtime_usec',
        'first_entry_monotonic_usec',
        'last_entry_realtime_usec',
        'sync_realtime_usec',
        'sync_boottime_usec',
        'startup_realtime_usec',
        'startup_monotonic_usec',
        'startup_message',
        'firmware_usec',
        'loader_usec',
        'kernel_usec',
        'initrd_usec',
        'userspace_usec',
        'total_usec',
        'linux_started_at_usec',
        'firmware_ms',
        'pressed_at_usec',
        'confirmed',
        'start_lost',
    ];

    private const REQUIRED_INTEGERS = ['first_entry_realtime_usec', 'first_entry_monotonic_usec', 'last_entry_realtime_usec', 'linux_started_at_usec', 'pressed_at_usec'];
    private const BOOLEANS = ['confirmed', 'start_lost'];

    /**
     * @param ?int $syncRealtimeUsec the time NTP first set the clock to; null when it did not in this boot
     * @param ?int $syncBoottimeUsec the uptime at that moment
     * @param ?int $startupRealtimeUsec when systemd wrote "Startup finished", by the unchecked clock
     * @param ?int $firmwareMs how long the firmware and the boot loader ran before Linux started; null when unknown
     * @param int $pressedAtUsec when Linux started, minus how long the firmware and the boot loader ran
     * @param bool $confirmed whether NTP had checked the clock the time was worked out from
     * @param bool $startLost whether the log no longer held the start of the boot
     */
    public function __construct(
        public string $bootId,
        public int $firstEntryRealtimeUsec,
        public int $firstEntryMonotonicUsec,
        public int $lastEntryRealtimeUsec,
        public ?int $syncRealtimeUsec,
        public ?int $syncBoottimeUsec,
        public ?int $startupRealtimeUsec,
        public ?int $startupMonotonicUsec,
        public ?string $startupMessage,
        public ?int $firmwareUsec,
        public ?int $loaderUsec,
        public ?int $kernelUsec,
        public ?int $initrdUsec,
        public ?int $userspaceUsec,
        public ?int $totalUsec,
        public int $linuxStartedAtUsec,
        public ?int $firmwareMs,
        public int $pressedAtUsec,
        public bool $confirmed,
        public bool $startLost,
    ) {
    }

    /**
     * @param array<string, mixed> $values keyed by FIELDS: the analyzer's JSON, or an archive row
     * @return ?self null when a value is missing or of the wrong kind
     */
    public static function fromArray(array $values): ?self
    {
        $bootId = $values['boot_id'] ?? null;
        if (!is_string($bootId) || !preg_match('/^[0-9a-f]{32}$/', $bootId)) {
            return null;
        }

        $typed = [];
        foreach (self::FIELDS as $field) {
            $value = $values[$field] ?? null;
            $boolean = in_array($field, self::BOOLEANS, true);
            $valid = match (true) {
                $field === 'boot_id' => true,
                $field === 'startup_message' => is_string($value) || $value === null,
                // SQLite has no booleans: the archive keeps 0 and 1.
                $boolean => is_bool($value) || $value === 0 || $value === 1,
                default => is_int($value) || ($value === null && !in_array($field, self::REQUIRED_INTEGERS, true)),
            };
            if (!$valid) {
                return null;
            }
            $typed[] = $boolean ? (bool) $value : $value;
        }

        return new self(...$typed);
    }

    /**
     * @return array<string, int|string|bool|null> keyed by FIELDS, in their order
     */
    public function toArray(): array
    {
        return array_combine(self::FIELDS, [
            $this->bootId,
            $this->firstEntryRealtimeUsec,
            $this->firstEntryMonotonicUsec,
            $this->lastEntryRealtimeUsec,
            $this->syncRealtimeUsec,
            $this->syncBoottimeUsec,
            $this->startupRealtimeUsec,
            $this->startupMonotonicUsec,
            $this->startupMessage,
            $this->firmwareUsec,
            $this->loaderUsec,
            $this->kernelUsec,
            $this->initrdUsec,
            $this->userspaceUsec,
            $this->totalUsec,
            $this->linuxStartedAtUsec,
            $this->firmwareMs,
            $this->pressedAtUsec,
            $this->confirmed,
            $this->startLost,
        ]);
    }

    /**
     * @param bool $archived whether these facts come from the archive rather than from the system log itself
     */
    public function measured(bool $archived = false): MeasuredBoot
    {
        return new MeasuredBoot($this->bootId, $this->pressedAtUsec / 1e6, $this->firmwareMs, $this->confirmed, $this->startLost, $archived);
    }
}
