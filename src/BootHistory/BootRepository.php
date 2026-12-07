<?php

declare(strict_types=1);

namespace WorkLog\BootHistory;

use WorkLog\Database\Database;

final readonly class BootRepository
{
    public function __construct(private Database $database)
    {
    }

    /**
     * @return list<BootRecord> in the order they were recorded
     */
    public function all(): array
    {
        return array_map(BootRecord::fromRow(...), $this->database->select('SELECT * FROM `boots` ORDER BY `id`'));
    }

    public function last(): ?BootRecord
    {
        $rows = $this->database->select('SELECT * FROM `boots` ORDER BY `id` DESC LIMIT 1');

        return $rows === [] ? null : BootRecord::fromRow($rows[0]);
    }

    /**
     * @return array<string, bool> the boots that have at least one row, and whether one of them is confirmed by NTP
     */
    public function bootIds(): array
    {
        $bootIds = [];
        foreach ($this->database->select('SELECT `boot_id`, MAX(`confirmed`) AS `confirmed` FROM `boots` GROUP BY `boot_id`') as $row) {
            $bootIds[(string) $row['boot_id']] = (bool) $row['confirmed'];
        }

        return $bootIds;
    }

    /**
     * @return list<bool> for each row of the boot, whether NTP had checked its time
     */
    public function confirmations(string $bootId): array
    {
        $rows = $this->database->select('SELECT `confirmed` FROM `boots` WHERE `boot_id` = ?', [$bootId]);

        return array_map(static fn (array $row): bool => (bool) $row['confirmed'], $rows);
    }

    /**
     * @param string $from a local time, Y-m-d H:i:s: included
     * @param string $to a local time, Y-m-d H:i:s: not included
     * @param bool $confirmedOnly count only the rows whose time NTP checked
     */
    public function hasOtherBootBetween(string $from, string $to, string $bootId, bool $confirmedOnly = false): bool
    {
        $rows = $this->database->select(
            'SELECT 1 FROM `boots` WHERE `pressed_at` >= ? AND `pressed_at` < ? AND `boot_id` <> ?' . ($confirmedOnly ? ' AND `confirmed` = 1' : '') . ' LIMIT 1',
            [$from, $to, $bootId]
        );

        return $rows !== [];
    }

    public function insert(BootRecord $record): void
    {
        $this->database->execute(
            'INSERT INTO `boots` (`id`, `boot_id`, `pressed_at`, `firmware_ms`, `confirmed`, `source`, `recorded_at`, `previous_hash`, `hash`, `signature`)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [
                $record->id,
                $record->bootId,
                $record->pressedAt,
                $record->firmwareMs,
                (int) $record->confirmed,
                $record->source,
                $record->recordedAt,
                $record->previousHash,
                $record->hash,
                $record->signature,
            ]
        );
    }
}
