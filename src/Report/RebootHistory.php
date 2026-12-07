<?php

declare(strict_types=1);

namespace WorkLog\Report;

use WorkLog\BootHistory\BootHistoryAudit;
use WorkLog\BootHistory\BootRecord;
use WorkLog\BootHistory\BootRepository;
use WorkLog\BootHistory\FirstBootOfDay;
use WorkLog\Database\DatabaseException;

/**
 * When the power button was pressed on each workday, from the boots table. Every row gets the quick check
 * first, and a row that fails it is left out and listed under the problems. The slow check against the system
 * log runs only when asked for: the work log runs it every hour anyway, and notifies when it finds something.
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
            return "Could not read the boots table - it is created by the statement in work-log.sql.\n{$exception->getMessage()}\n";
        }

        [$verified, $problems] = $this->audit->verify($records);
        if ($compareWithJournal) {
            $problems = [...$problems, ...$this->audit->compareWithJournal($records, $verified)];
        }

        $lines = $this->firstBootOfEachDay($verified);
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
            $lines[] = 'No problems: every row passes the checks, and matches the system log where it still holds the boot.';
        }

        return implode("\n", $lines) . "\n";
    }

    /**
     * @param list<BootRecord> $records
     * @return list<string>
     */
    private function firstBootOfEachDay(array $records): array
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

            $lines[] = BootRecord::displayTime($record->pressedAt) . ($notes === [] ? '' : '  (' . implode('; ', $notes) . ')');
        }

        return $lines;
    }
}
