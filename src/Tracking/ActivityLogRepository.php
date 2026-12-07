<?php

declare(strict_types=1);

namespace WorkLog\Tracking;

use WorkLog\Database\Database;

final readonly class ActivityLogRepository
{
    public function __construct(private Database $database)
    {
    }

    public function findId(int $windowDetailId, string $date): ?int
    {
        $rows = $this->database->select(
            'SELECT `id` FROM `activity_log` WHERE `window_detail_id` = ? AND `date` = ?',
            [$windowDetailId, $date]
        );

        return empty($rows[0]['id']) ? null : (int) $rows[0]['id'];
    }

    public function create(int $windowDetailId, string $date, float $seconds): void
    {
        $this->database->insert(
            'INSERT INTO `activity_log` (`window_detail_id`, `date`, `seconds`) VALUES (?, ?, CAST(? AS DECIMAL(10, 3)))',
            [$windowDetailId, $date, $seconds]
        );
    }

    public function addSeconds(int $id, float $seconds): void
    {
        $this->database->execute(
            'UPDATE activity_log SET `seconds` = `seconds` + CAST(? AS DECIMAL(10, 3)) WHERE `id` = ?',
            [$seconds, $id]
        );
    }
}
