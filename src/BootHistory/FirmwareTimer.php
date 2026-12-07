<?php

declare(strict_types=1);

namespace WorkLog\BootHistory;

/**
 * How long the firmware and the boot loader ran before Linux started, as the firmware itself measured it
 * from power-on (the ACPI firmware performance table). systemd prefers EFI variables, which root can
 * write; this table only the firmware writes.
 */
final readonly class FirmwareTimer
{
    public const DEFAULT_DIRECTORY = '/sys/firmware/acpi/fpdt/boot';

    // systemd does not believe more than an hour either.
    private const MAX_MILLISECONDS = 3_600_000;

    public function __construct(private string $directory = self::DEFAULT_DIRECTORY)
    {
    }

    /**
     * @return ?int null when the firmware does not say
     */
    public function milliseconds(): ?int
    {
        $path = "$this->directory/exitbootservice_end_ns";
        $nanoseconds = is_readable($path) ? trim((string) file_get_contents($path)) : '';
        if (!preg_match('/^\d+$/', $nanoseconds)) {
            return null;
        }

        $milliseconds = (int) round((int) $nanoseconds / 1_000_000);

        return $milliseconds > 0 && $milliseconds <= self::MAX_MILLISECONDS ? $milliseconds : null;
    }
}
