<?php

declare(strict_types=1);

namespace WorkLog\Tracking;

use DateTimeImmutable;

final class Workday
{
    /**
     * @param string $workdayStart as HH:MM - anything before that still belongs to the day before
     */
    public static function dateFor(DateTimeImmutable $now, string $workdayStart): string
    {
        if ($now->format('H:i') < $workdayStart) {
            $now = $now->modify('-1 day');
        }

        return $now->format('Y-m-d');
    }
}
