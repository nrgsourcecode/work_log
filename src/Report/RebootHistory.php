<?php

declare(strict_types=1);

namespace WorkLog\Report;

use WorkLog\BootHistory\BootHistoryAudit;
use WorkLog\BootHistory\BootRecord;
use WorkLog\BootHistory\BootRepository;
use WorkLog\BootHistory\FirstBootOfDay;
use WorkLog\BootHistory\TimestampToken;
use WorkLog\Database\DatabaseException;

/**
 * When the power button was pressed on each workday, from the boots table, and when a timestamp authority outside
 * this machine first vouched for the row. Every row gets the quick check first, and a row that fails it is left out
 * and listed under the problems. The slow check - against the system log, and of the timestamps' signatures - runs
 * only when asked for: the work log runs it every hour anyway, and notifies when it finds something.
 */
final readonly class RebootHistory
{
    public function __construct(
        private BootRepository $repository,
        private BootHistoryAudit $audit,
        private FirstBootOfDay $firstBootOfDay,
    ) {
    }

    /**
     * @param bool $compareWithJournal also run the slow check against the system log
     */
    public function render(bool $compareWithJournal = false): string
    {
        try {
            $records = $this->repository->all();
        } catch (DatabaseException $exception) {
            return "Could not read the boots table, which the site blocker service keeps in /var/lib/work-log/boot-history.sqlite.\n{$exception->getMessage()}\n";
        }

        [$verified, $problems] = $this->audit->verify($records);
        [$timestamps, $timestampProblems] = $this->audit->timestamps($records, $compareWithJournal);
        $problems = [...$problems, ...$timestampProblems];
        if ($compareWithJournal) {
            $problems = [...$problems, ...$this->audit->compareWithJournal($records, $verified)];
        }

        $lines = $this->firstBootOfEachDay($verified, $timestamps);
        if ($lines === []) {
            $lines[] = 'No boots are recorded yet.';
        }

        if ($problems !== []) {
            $lines[] = '';
            $lines[] = 'Problems:';
            foreach ($problems as $problem) {
                $lines[] = "- $problem";
            }
        } elseif ($compareWithJournal) {
            $lines[] = '';
            $lines[] = 'No problems: every row passes the checks, and matches the system log, or the boot archive where the log no longer holds the boot.';
        }

        return implode("\n", $lines) . "\n";
    }

    /**
     * @param list<BootRecord> $records
     * @param array<int, array{authority: string, token: TimestampToken}> $timestamps by row id, the one that covers it
     * @return list<string>
     */
    private function firstBootOfEachDay(array $records, array $timestamps): array
    {
        // A boot recorded again once NTP set the clock: only that row counts.
        $confirmedBoots = [];
        foreach ($records as $record) {
            if ($record->confirmed) {
                $confirmedBoots[$record->bootId] = true;
            }
        }
        $records = array_filter($records, static fn (BootRecord $record): bool => $record->confirmed || !isset($confirmedBoots[$record->bootId]));

        $lines = [];
        foreach ($this->firstBootOfDay->select(array_values($records), static fn (BootRecord $record): string => $record->pressedAt) as $record) {
            $notes = [];
            if (!$record->confirmed) {
                $notes[] = 'clock not checked by NTP';
            }
            if ($record->firmwareMs === null) {
                $notes[] = 'firmware time unknown, so this is when Linux started';
            }
            if (isset($timestamps[$record->id])) {
                $notes[] = self::timestampNote($record, $timestamps[$record->id]);
            }

            $lines[] = BootRecord::displayTime($record->pressedAt) . ($notes === [] ? '' : '  (' . implode('; ', $notes) . ')');
        }

        return $lines;
    }

    /**
     * @param array{authority: string, token: TimestampToken} $timestamp
     */
    private static function timestampNote(BootRecord $record, array $timestamp): string
    {
        // D Y-m-d H:i:s
        $stampedAt = BootRecord::displayTime(BootRecord::formatTime($timestamp['token']->time));
        $sameDay = substr($stampedAt, 0, 14) === substr(BootRecord::displayTime($record->pressedAt), 0, 14);

        return $sameDay ? "timestamped by {$timestamp['authority']} at " . substr($stampedAt, 15) : "timestamped by {$timestamp['authority']} on $stampedAt";
    }
}
