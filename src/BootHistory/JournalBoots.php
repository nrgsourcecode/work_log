<?php

declare(strict_types=1);

namespace WorkLog\BootHistory;

use RuntimeException;
use WorkLog\System\CommandRunner;

/**
 * Reads boot times from the system log:
 * - When Linux started: from the entry where NTP first set the clock, which timesyncd writes with the time it
 *   set and the uptime at that moment. Without one, the "Startup finished" entry gives what the unchecked clock said,
 *   and without that, the first entry the log holds for the boot - unless that is not from the start of the boot.
 * - How long the firmware and the boot loader ran: from the "Startup finished" entry.
 *
 * Any program can write a log entry with any MESSAGE_ID and fields, so only entries from the timesyncd service
 * and from systemd itself (PID 1) are believed: the log adds _SYSTEMD_UNIT and _PID itself, and no program can fake them.
 */
final readonly class JournalBoots
{
    private const TIME_SYNCHRONIZED = '7c8a41f37b764941a0e1780b1be2f037';
    private const STARTUP_FINISHED = 'b07a249cd024414a82dd00cd181378ff';
    private const TIMESYNCD_UNIT = 'systemd-timesyncd.service';
    private const FIELDS = '_BOOT_ID,_PID,_SYSTEMD_UNIT,MESSAGE_ID,MESSAGE,REALTIME_USEC,BOOTTIME_USEC';
    private const MAX_FIRMWARE_MILLISECONDS = 3_600_000;

    // A boot's first entry in the log comes this soon after Linux started, at most, if the log still holds its start.
    private const MAX_FIRST_ENTRY_SECONDS = 120;

    private const TIMESPAN_UNITS = ['h' => 3600, 'min' => 60, 's' => 1, 'ms' => 0.001, 'us' => 0.000_001, 'µs' => 0.000_001];

    public function __construct(private CommandRunner $shell)
    {
    }

    /**
     * @return list<MeasuredBoot> every boot the log still holds, oldest first
     */
    public function boots(): array
    {
        $listing = $this->shell->run('journalctl --list-boots --output=json --no-pager 2>/dev/null');
        $boots = json_decode($listing->output(), true);
        if (!$listing->succeeded() || !is_array($boots)) {
            throw new RuntimeException('Could not list the boots in the system log');
        }

        [$synchronizedAt, $started] = $this->timingEntries();

        $measured = [];
        foreach ($boots as $boot) {
            $bootId = (string) ($boot['boot_id'] ?? '');
            if ($bootId === '') {
                continue;
            }

            $startLost = false;
            $linuxStartedAt = $synchronizedAt[$bootId] ?? null;
            if ($linuxStartedAt === null && isset($started[$bootId])) {
                $linuxStartedAt = self::linuxStartedAtFromEntry($started[$bootId]);
            }
            if ($linuxStartedAt === null) {
                // Neither entry: the first one the log holds for the boot tells, if it is from the start of the boot.
                $first = $this->firstEntry($bootId);
                $startLost = $first === null || (int) $first['__MONOTONIC_TIMESTAMP'] > self::MAX_FIRST_ENTRY_SECONDS * 1_000_000;
                $linuxStartedAt = $startLost ? (int) ($boot['first_entry'] ?? 0) / 1e6 : self::linuxStartedAtFromEntry($first);
            }
            $firmwareMs = isset($started[$bootId]) ? self::firmwareMilliseconds((string) ($started[$bootId]['MESSAGE'] ?? '')) : null;

            $measured[] = new MeasuredBoot($bootId, $linuxStartedAt - ($firmwareMs ?? 0) / 1000, $firmwareMs, isset($synchronizedAt[$bootId]), $startLost);
        }

        return $measured;
    }

    /**
     * @return ?float when Linux started in the given boot, worked out from the entry where NTP first set the
     *     clock; null while there is none
     */
    public function linuxStartedAt(string $bootId): ?float
    {
        $result = $this->shell->run(sprintf(
            'journalctl _BOOT_ID=%s MESSAGE_ID=%s _SYSTEMD_UNIT=%s --output=json --no-pager --output-fields=%s 2>/dev/null',
            escapeshellarg($bootId),
            self::TIME_SYNCHRONIZED,
            self::TIMESYNCD_UNIT,
            self::FIELDS
        ));

        foreach ($result->lines as $line) {
            $entry = json_decode($line, true);
            $linuxStartedAt = is_array($entry) ? self::linuxStartedAtFromSynchronization($entry) : null;
            if ($linuxStartedAt !== null) {
                return $linuxStartedAt;
            }
        }

        return null;
    }

    /**
     * @param string $message "Startup finished in 7.978s (firmware) + 3.329s (loader) + 6.134s (kernel) + ..."
     */
    public static function firmwareMilliseconds(string $message): ?int
    {
        if (!preg_match('/ in (.+?) \(firmware\) \+ (.+?) \(loader\)/', $message, $matches)) {
            return null;
        }

        $firmware = self::seconds($matches[1]);
        $loader = self::seconds($matches[2]);
        if ($firmware === null || $loader === null) {
            return null;
        }

        $milliseconds = (int) round(($firmware + $loader) * 1000);

        return $milliseconds > 0 && $milliseconds <= self::MAX_FIRMWARE_MILLISECONDS ? $milliseconds : null;
    }

    /**
     * @param string $timespan as systemd writes one: "7.978s", "823ms", "1min 2.345s"
     */
    public static function seconds(string $timespan): ?float
    {
        if (!preg_match('/^(\d+(\.\d+)?(h|min|ms|us|µs|s) ?)+$/u', $timespan)) {
            return null;
        }

        preg_match_all('/(\d+(?:\.\d+)?)(h|min|ms|us|µs|s)/u', $timespan, $parts, PREG_SET_ORDER);
        $seconds = 0.0;
        foreach ($parts as [, $number, $unit]) {
            $seconds += (float) $number * self::TIMESPAN_UNITS[$unit];
        }

        return $seconds;
    }

    /**
     * @return ?array<string, mixed> the oldest entry the log holds for the boot
     */
    private function firstEntry(string $bootId): ?array
    {
        $result = $this->shell->run(sprintf(
            'journalctl _BOOT_ID=%s --output=json --output-fields=_BOOT_ID --no-pager 2>/dev/null | head -n 1',
            escapeshellarg($bootId)
        ));
        $entry = json_decode($result->output(), true);

        return is_array($entry) && is_numeric($entry['__REALTIME_TIMESTAMP'] ?? null) && is_numeric($entry['__MONOTONIC_TIMESTAMP'] ?? null) ? $entry : null;
    }

    /**
     * What the clock said when Linux started, by an entry's time and the uptime then. The clock was not checked.
     *
     * @param array<string, mixed> $entry
     */
    private static function linuxStartedAtFromEntry(array $entry): float
    {
        return ((int) $entry['__REALTIME_TIMESTAMP'] - (int) $entry['__MONOTONIC_TIMESTAMP']) / 1e6;
    }

    /**
     * The time timesyncd set the clock to, minus the uptime at that moment. Not the entry's own timestamp:
     * NTP corrects an error under 0.4 s gradually, and the uptime along with the clock, so when the entry is
     * written, and from then on, the clock minus the uptime can still be that far off.
     *
     * @param array<string, mixed> $entry
     */
    private static function linuxStartedAtFromSynchronization(array $entry): ?float
    {
        $realtime = (string) ($entry['REALTIME_USEC'] ?? '');
        $boottime = (string) ($entry['BOOTTIME_USEC'] ?? '');
        if (($entry['_SYSTEMD_UNIT'] ?? null) !== self::TIMESYNCD_UNIT || !ctype_digit($realtime) || !ctype_digit($boottime)) {
            return null;
        }

        return ((int) $realtime - (int) $boottime) / 1e6;
    }

    /**
     * @return array{array<string, float>, array<string, array<string, string>>} per boot id: when Linux started,
     *     from the first entry where NTP set the clock, and systemd's "Startup finished" entry
     */
    private function timingEntries(): array
    {
        $result = $this->shell->run(
            'journalctl --output=json --no-pager --output-fields=' . self::FIELDS
            . ' MESSAGE_ID=' . self::TIME_SYNCHRONIZED . ' MESSAGE_ID=' . self::STARTUP_FINISHED . ' 2>/dev/null'
        );

        $synchronizedAt = [];
        $started = [];
        foreach ($result->lines as $line) {
            $entry = json_decode($line, true);
            if (!is_array($entry) || !isset($entry['_BOOT_ID'], $entry['MESSAGE_ID'], $entry['__REALTIME_TIMESTAMP'], $entry['__MONOTONIC_TIMESTAMP'])) {
                continue;
            }

            $bootId = (string) $entry['_BOOT_ID'];
            if ($entry['MESSAGE_ID'] === self::TIME_SYNCHRONIZED) {
                $synchronizedAt[$bootId] ??= self::linuxStartedAtFromSynchronization($entry);
            } elseif (($entry['_PID'] ?? '') === '1') {
                // The system manager's; a user's manager logs its own "Startup finished" too.
                $started[$bootId] ??= $entry;
            }
        }

        return [array_filter($synchronizedAt, static fn (?float $time): bool => $time !== null), $started];
    }
}
