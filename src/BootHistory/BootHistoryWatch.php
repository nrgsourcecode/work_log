<?php

declare(strict_types=1);

namespace WorkLog\BootHistory;

use JsonException;
use RuntimeException;
use WorkLog\Desktop\Notifier;
use WorkLog\System\Clock;
use WorkLog\System\JsonFile;

/**
 * Runs both checks of the boot history from the work log - at its start and then every hour - and notifies
 * when they find a problem it has not notified about yet.
 *
 * The problems it last found are kept in a file, so one that stays is notified once, not again at every start of
 * the work log; php reboot-history.php --check still lists them all. One that goes away and comes back is new again.
 */
final class BootHistoryWatch
{
    private const CHECK_INTERVAL_SECONDS = 3600;

    // Shown in the notification; the rest are in php reboot-history.php --check.
    private const MAX_NOTIFIED_PROBLEMS = 3;

    private ?float $nextCheckAt = null;
    /** @var ?list<string> null until read from the file, at the first check */
    private ?array $notified = null;

    /**
     * @param JsonFile $notifiedFile where the problems it last found are kept between starts
     */
    public function __construct(
        private readonly BootHistoryAudit $audit,
        private readonly Clock $clock,
        private readonly Notifier $notifier,
        private readonly JsonFile $notifiedFile,
    ) {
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
        $notified = $this->notified ?? $this->readNotified();
        $new = array_values(array_diff($problems, $notified));
        $this->notified = $problems;
        if ($problems !== $notified) {
            $this->saveNotified($problems);
        }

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

    /**
     * @return list<string> none when the file is missing or unreadable: then every problem is notified again
     */
    private function readNotified(): array
    {
        $notified = $this->notifiedFile->read()['problems'] ?? [];

        return is_array($notified) ? array_values(array_filter($notified, is_string(...))) : [];
    }

    /**
     * @param list<string> $problems
     */
    private function saveNotified(array $problems): void
    {
        try {
            $this->notifiedFile->write(['problems' => $problems]);
        } catch (RuntimeException | JsonException) {
            // Not worth stopping the work log for: the next start notifies about these again.
        }
    }
}
