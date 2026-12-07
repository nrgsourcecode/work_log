<?php

declare(strict_types=1);

namespace WorkLog\BootHistory;

use WorkLog\Desktop\Notifier;
use WorkLog\System\Clock;

/**
 * Runs both checks of the boot history from the work log - at its start and then every hour - and notifies
 * when they find a problem it has not notified about yet.
 */
final class BootHistoryWatch
{
    private const CHECK_INTERVAL_SECONDS = 3600;

    // Shown in the notification; the rest are in php reboot-history.php --check.
    private const MAX_NOTIFIED_PROBLEMS = 3;

    private ?float $nextCheckAt = null;
    /** @var list<string> */
    private array $notified = [];

    public function __construct(private readonly BootHistoryAudit $audit, private readonly Clock $clock, private readonly Notifier $notifier)
    {
    }

    /**
     * @throws \WorkLog\Database\DatabaseException
     */
    public function check(): void
    {
        $uptime = $this->clock->uptime();
        if ($this->nextCheckAt !== null && $uptime < $this->nextCheckAt) {
            return;
        }

        $this->nextCheckAt = $uptime + self::CHECK_INTERVAL_SECONDS;
        $problems = $this->audit->problems();
        $new = array_values(array_diff($problems, $this->notified));
        $this->notified = $problems;
        if ($new === []) {
            return;
        }

        $shown = array_slice($new, 0, self::MAX_NOTIFIED_PROBLEMS);
        if (count($new) > count($shown)) {
            $shown[] = sprintf('and %d more', count($new) - count($shown));
        }
        $shown[] = 'Details: php reboot-history.php --check';

        $this->notifier->notify(count($new) === 1 ? 'Boot history: a problem' : sprintf('Boot history: %d problems', count($new)), implode("\n", $shown), 'error');
    }
}
