<?php

declare(strict_types=1);

namespace WorkLog\BootHistory;

use DateTimeImmutable;

/**
 * Which boot started a workday: the first one of the day at or after DAY_START. An earlier one - working past
 * midnight, say - does not count for either day.
 *
 * DAY_START is here rather than in settings.json, which anyone can edit at once: it decides which boot gets
 * recorded, so changing it takes the same 72-hour wait as any other change to the root-owned code. It is not
 * the work log's workdayStart setting, which decides which day tracked time belongs to.
 */
final readonly class FirstBootOfDay
{
    public const DAY_START = '05:00:00';

    /**
     * @param string $pressedAt a stored local time: Y-m-d H:i:s.v
     */
    public function counts(string $pressedAt): bool
    {
        return substr($pressedAt, 11, 8) >= self::DAY_START;
    }

    /**
     * @template T
     * @param list<T> $boots
     * @param callable(T): string $pressedAt the stored local time of a boot
     * @return array<string, T> the first boot of each day that counts, by date, oldest first
     */
    public function select(array $boots, callable $pressedAt): array
    {
        usort($boots, static fn (mixed $a, mixed $b): int => $pressedAt($a) <=> $pressedAt($b));

        $first = [];
        foreach ($boots as $boot) {
            $time = $pressedAt($boot);
            $date = substr($time, 0, 10);
            if (!isset($first[$date]) && $this->counts($time)) {
                $first[$date] = $boot;
            }
        }

        return $first;
    }

    /**
     * The first boot of each day in the system log. A boot whose start the log has lost - the oldest one, once
     * the log is rotated - is left out, and so is every boot after it until the next DAY_START: it may have been
     * the first boot of that day itself.
     *
     * @param list<MeasuredBoot> $boots
     * @return array<string, MeasuredBoot> by date, oldest first
     */
    public function selectFromJournal(array $boots): array
    {
        $unknown = [];
        foreach ($boots as $boot) {
            if ($boot->startLost) {
                $unknown[] = [BootRecord::formatTime($boot->pressedAt), $this->nextDayStart(BootRecord::formatTime($boot->pressedAt))];
            }
        }

        $known = array_filter($boots, static function (MeasuredBoot $boot) use ($unknown): bool {
            $time = BootRecord::formatTime($boot->pressedAt);
            foreach ($unknown as [$from, $to]) {
                if ($time >= $from && $time < $to) {
                    return false;
                }
            }

            return !$boot->startLost;
        });

        return $this->select(array_values($known), static fn (MeasuredBoot $boot): string => BootRecord::formatTime($boot->pressedAt));
    }

    /**
     * @param string $time a stored local time: Y-m-d H:i:s.v
     * @return string the first DAY_START after it, as a stored local time without the milliseconds
     */
    private function nextDayStart(string $time): string
    {
        $date = substr($time, 0, 10);
        if (!$this->counts($time)) {
            return "$date " . self::DAY_START;
        }

        return (new DateTimeImmutable($date))->modify('+1 day')->format('Y-m-d') . ' ' . self::DAY_START;
    }
}
