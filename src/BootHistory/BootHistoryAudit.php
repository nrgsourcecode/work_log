<?php

declare(strict_types=1);

namespace WorkLog\BootHistory;

use Throwable;
use WorkLog\System\Clock;
use WorkLog\System\JsonFile;

/**
 * Checks the boots table, in two parts.
 *
 * The quick check, every time the history is shown: each row's hash and signature, that it continues from the
 * row before it, and that no row is missing - not even the newest, which the service's own copy of the last
 * row shows.
 *
 * The slow check, against the system log, for as long as it still holds the boot, and against the boot archive's
 * copy of it after that (the work log runs it every hour, and reboot-history.php --check): every row must be of a
 * boot in the log and match the time worked out from it, and the first boot of every day in the log must have a row.
 * That catches a row with a valid signature but a wrong time, which only someone who read the secret key with sudo
 * could make - as long as the log holds the boot: the archive is signed with the same key. Rows of boots whose start
 * the log no longer holds, nor the archive from before, cannot be checked, and are named together in one line.
 *
 * And the timestamps from authorities outside this machine (BootTimestamps), which no key here can make: that each is
 * of its row as the row is now, and in the slow check that each is signed by an authority, and those of the archive
 * too. A row made or changed afterwards, even with the key, has no timestamp from before then.
 */
final readonly class BootHistoryAudit
{
    // The service and the log agree to the millisecond: the difference is how the firmware time was rounded.
    private const TOLERANCE_SECONDS = 0.1;

    // The service records a boot within NTP_WAIT_SECONDS; until a little after that, a missing row is no problem yet.
    public const RECORDING_GRACE_SECONDS = BootRecorder::NTP_WAIT_SECONDS + 300;

    // Listed one by one up to this many; more than that is one line.
    private const MAX_LISTED_UNRECORDED_BOOTS = 3;

    public function __construct(
        private BootRepository $repository,
        private BootSignature $signature,
        private JsonFile $chainState,
        private JournalBoots $journal,
        private BootArchive $archive,
        private BootTimestamps $timestamps,
        private Clock $clock,
        private FirstBootOfDay $firstBootOfDay,
    ) {
    }

    /**
     * Both checks.
     *
     * @return list<string>
     */
    public function problems(): array
    {
        $records = $this->repository->all();
        [$verified, $problems] = $this->verify($records);

        return [...$problems, ...$this->timestamps($records, true)[1], ...$this->compareWithJournal($records, $verified)];
    }

    /**
     * Which timestamp covers each row, and the problems with them.
     *
     * @param list<BootRecord> $records every row, in the order they were recorded
     * @param bool $slow the slow check: each timestamp's signature too, and the boot archive's timestamps
     * @return array{array<int, array{authority: string, token: TimestampToken}>, list<string>} by row id, the
     *     timestamp that covers it; and the problems
     */
    public function timestamps(array $records, bool $slow): array
    {
        // A row with no timestamp for a day is a problem only once the service has had time to get one in this boot:
        // the machine may have been offline, or off, since.
        $unstampedBefore = $this->clock->uptime() >= self::RECORDING_GRACE_SECONDS
            ? $this->clock->wallTime() - BootTimestamps::MAX_UNSTAMPED_SECONDS
            : null;
        $rows = array_map(static fn (BootRecord $record): ChainedRow => $record->chained(), $records);
        [$covered, $problems] = $this->timestamps->check(BootTimestamps::BOOTS, 'Rows', $rows, $slow, $unstampedBefore);
        if ($slow) {
            [, $archiveProblems] = $this->timestamps->check(BootTimestamps::ARCHIVE, 'Archived boots', $this->archive->chainedRows(), true, $unstampedBefore);
            $problems = [...$problems, ...$archiveProblems];
        }

        return [$covered, $problems];
    }

    /**
     * The quick check.
     *
     * @param list<BootRecord> $records every row, in the order they were recorded
     * @return array{list<BootRecord>, list<string>} the rows that pass, and the problems
     */
    public function verify(array $records): array
    {
        $problems = [];
        $keyCount = count($this->signature->publicKeys());
        if ($keyCount === 0 && $records !== []) {
            $problems[] = 'There is no public key to check the rows with, so none of them can be trusted.';
        } elseif ($keyCount > 1) {
            $problems[] = "The signing key was lost and made anew; rows are checked against all $keyCount keys there were.";
        }

        $verified = [];
        $expectedId = 1;
        $previousHash = BootChain::FIRST_PREVIOUS_HASH;
        $previousIntact = true;
        foreach ($records as $record) {
            if ($record->id > $expectedId) {
                $problems[] = self::missingRows($expectedId, $record->id - 1);
            }

            $message = $record->message();
            $intact = hash_equals(hash('sha256', $message), $record->hash) && $this->signature->verify($message, $record->signature);
            if (!$intact) {
                $problems[] = sprintf('Row %d (%s) was changed after it was recorded.', $record->id, BootRecord::displayTime($record->pressedAt));
            } elseif ($record->id === $expectedId && $previousIntact && $record->previousHash !== $previousHash) {
                $problems[] = sprintf('Row %d (%s) does not continue from row %d.', $record->id, BootRecord::displayTime($record->pressedAt), $record->id - 1);
            } else {
                $verified[] = $record;
            }

            $expectedId = $record->id + 1;
            $previousHash = $record->hash;
            $previousIntact = $intact;
        }

        // The service keeps the number and hash of the last row it wrote, which catches deleted rows at the end too.
        $state = $this->chainState->read();
        $lastId = (int) ($state['id'] ?? 0);
        if ($lastId >= $expectedId) {
            $problems[] = self::missingRows($expectedId, $lastId);
        } elseif ($lastId > 0 && $lastId === $expectedId - 1 && ($state['hash'] ?? null) !== $previousHash) {
            $problems[] = "Row $lastId is not the row the service wrote.";
        }

        return [$verified, $problems];
    }

    /**
     * The slow check.
     *
     * @param list<BootRecord> $records every row
     * @param list<BootRecord> $verified the rows that passed the quick check
     * @return list<string> the problems
     */
    public function compareWithJournal(array $records, array $verified): array
    {
        try {
            $boots = $this->journal->boots();
        } catch (Throwable) {
            return ['Could not read the system log, so the rows could not be compared with it.'];
        }

        $bootsById = [];
        foreach ($boots as $boot) {
            $bootsById[$boot->bootId] = $boot;
        }

        $confirmedBoots = [];
        foreach ($verified as $record) {
            if ($record->confirmed) {
                $confirmedBoots[$record->bootId] = true;
            }
        }

        // A boot from before then may be one the log deleted before the archive was there to keep it.
        $knownFrom = $boots === [] ? null : min(array_map(static fn (MeasuredBoot $boot): float => $boot->pressedAt, $boots));

        $problems = [];
        $unchecked = [];
        foreach ($verified as $record) {
            $boot = $bootsById[$record->bootId] ?? null;
            if ($boot !== null && $boot->startLost) {
                // Neither the log nor the archive holds the start of that boot. The row of an earlier, unchecked
                // time is left out when the boot has a row NTP checked: that one stands for the boot.
                if ($record->confirmed || !isset($confirmedBoots[$record->bootId])) {
                    $unchecked[] = $record;
                }
                $problem = null;
            } elseif ($boot !== null) {
                $problem = $this->mismatch($record, $boot, isset($confirmedBoots[$record->bootId]));
            } elseif ($knownFrom !== null && BootRecord::timestamp($record->pressedAt) > $knownFrom) {
                $problem = sprintf('Row %d (%s) is of a boot that neither the system log nor the boot archive has, though they go back further.', $record->id, BootRecord::displayTime($record->pressedAt));
            } else {
                $problem = null;
            }
            if ($problem !== null) {
                $problems[] = $problem;
            }
        }

        if ($unchecked !== []) {
            $problems[] = self::uncheckedRows($unchecked);
        }

        return [...$problems, ...$this->unrecordedBoots($records, $boots), ...$this->journal->archiveProblems()];
    }

    /**
     * One line for all of them: they stay the same until the log deletes the rest of those boots, so the work log
     * notifies about them once.
     *
     * @param non-empty-list<BootRecord> $records in the order they were recorded
     */
    private static function uncheckedRows(array $records): string
    {
        $first = $records[0];
        if (count($records) === 1) {
            return sprintf(
                'Row %d (%s) cannot be checked: the system log no longer has the start of its boot, and the boot archive has no copy from before.',
                $first->id,
                BootRecord::displayTime($first->pressedAt)
            );
        }

        $last = $records[count($records) - 1];

        return sprintf(
            '%d rows, from row %d (%s) to row %d (%s), cannot be checked: the system log no longer has the start of their boots, and the boot archive has no copy from before.',
            count($records),
            $first->id,
            BootRecord::displayTime($first->pressedAt),
            $last->id,
            BootRecord::displayTime($last->pressedAt)
        );
    }

    /**
     * @param MeasuredBoot $boot a boot whose start the log or the archive holds
     * @param bool $bootConfirmed whether the boot also has a row whose time NTP checked
     */
    private function mismatch(BootRecord $record, MeasuredBoot $boot, bool $bootConfirmed): ?string
    {
        if ($bootConfirmed && !$record->confirmed) {
            // Recorded before NTP set the clock; the row recorded after it is compared instead.
            return null;
        }

        $log = $boot->archived ? 'the boot archive' : 'the system log';
        if ($record->confirmed && !$boot->confirmed) {
            return sprintf('Row %d (%s) says NTP checked the clock, but %s has no NTP entry for that boot.', $record->id, BootRecord::displayTime($record->pressedAt), $log);
        }

        // Where the log does not say how long the firmware ran, the row's firmware time is taken as it is.
        $linuxStartedAt = $boot->pressedAt + ($boot->firmwareMs ?? 0) / 1000;
        $pressedAt = $linuxStartedAt - ($boot->firmwareMs ?? $record->firmwareMs ?? 0) / 1000;
        if (abs(BootRecord::timestamp($record->pressedAt) - $pressedAt) <= self::TOLERANCE_SECONDS) {
            return null;
        }

        return sprintf(
            'Row %d says the button was pressed at %s, but %s says %s.',
            $record->id,
            BootRecord::displayTime($record->pressedAt, true),
            $log,
            BootRecord::displayTime(BootRecord::formatTime($pressedAt), true)
        );
    }

    /**
     * @param list<BootRecord> $records
     * @param list<MeasuredBoot> $boots
     * @return list<string>
     */
    private function unrecordedBoots(array $records, array $boots): array
    {
        $recorded = [];
        foreach ($records as $record) {
            $recorded[$record->bootId] = true;
        }

        $problems = [];
        $unrecorded = [];
        $currentBootId = $this->clock->bootId();
        foreach ($this->firstBootOfDay->selectFromJournal($boots) as $boot) {
            if (isset($recorded[$boot->bootId])) {
                continue;
            }

            if ($boot->bootId !== $currentBootId) {
                $unrecorded[] = BootRecord::displayTime(BootRecord::formatTime($boot->pressedAt));
            } elseif ($this->clock->uptime() >= self::RECORDING_GRACE_SECONDS) {
                $problems[] = sprintf('This boot is not recorded, %d minutes after it started. Is the site blocker service running?', intdiv((int) $this->clock->uptime(), 60));
            }
        }

        if (count($unrecorded) > self::MAX_LISTED_UNRECORDED_BOOTS) {
            $problems[] = sprintf('%d first boots of the day in the system log are not recorded, from %s to %s. Is the site blocker service running?', count($unrecorded), $unrecorded[0], end($unrecorded));
        } else {
            foreach ($unrecorded as $time) {
                $problems[] = "The boot of $time is not recorded.";
            }
        }

        return $problems;
    }

    private static function missingRows(int $from, int $to): string
    {
        return $from === $to ? "Row $from is missing." : "Rows $from-$to are missing.";
    }
}
