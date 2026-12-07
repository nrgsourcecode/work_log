<?php

declare(strict_types=1);

namespace WorkLog\SiteBlocker;

use WorkLog\System\Clock;
use WorkLog\System\JsonFile;

/**
 * Counts the time that the cooling-off waits for, in a way that setting the system clock cannot
 * speed up:
 *
 * - While the machine stays up, a stretch of time only counts as far as the uptime agrees with
 *   the system clock, so moving the clock forward adds nothing.
 * - Time the machine was off can only be told by the system clock. It counts once NTP has
 *   synchronized the clock after a boot, which also undoes a clock that was moved forward while
 *   the machine was off. Without NTP, the time the machine was off does not count yet.
 * - The time off is measured from the trusted time: the last time NTP vouched for, moved on only
 *   by the seconds that were counted since. The clock itself is not trusted for that: one that
 *   was set back would otherwise make the time off look longer once NTP sets it right.
 */
final class TrustedClock
{
    private const SAVE_INTERVAL_SECONDS = 60;
    private const NTP_WAIT_SECONDS = 600;

    private ?array $state = null;
    private float $savedAt = -INF;

    public function __construct(private readonly JsonFile $file, private readonly Clock $clock)
    {
    }

    /**
     * @return float the trusted seconds counted so far - call it on every check
     */
    public function elapsed(): float
    {
        $this->state ??= $this->file->read();
        $elapsed = (float) ($this->state['elapsed'] ?? 0.0);
        $trustedTime = is_numeric($this->state['trustedTime'] ?? null) ? (float) $this->state['trustedTime'] : null;

        $bootId = $this->clock->bootId();
        $rebooted = ($this->state['bootId'] ?? null) !== $bootId;

        // Asked before the clock is read: NTP may set the clock in between, and a time read before that must
        // not count as checked.
        $synchronized = ($rebooted || $trustedTime === null) && $this->clock->isSynchronized();
        $now = [
            'wallTime' => $this->clock->wallTime(),
            'uptime' => $this->clock->uptime(),
            'bootId' => $bootId,
        ];

        $seconds = $this->trustedSecondsSinceLastCheck($now, $rebooted, $synchronized, $trustedTime);
        if ($seconds === null) {
            return $elapsed;
        }

        $this->state = [
            'elapsed' => $elapsed + $seconds,
            // Without a time NTP vouched for yet, the first one it does becomes the starting point.
            'trustedTime' => $trustedTime !== null ? $trustedTime + $seconds : ($synchronized ? $now['wallTime'] : null),
        ] + $now;

        // Saving now and then is enough: after a restart the time since the last save is counted the same way.
        if ($rebooted || $now['uptime'] - $this->savedAt >= self::SAVE_INTERVAL_SECONDS) {
            $this->file->write($this->state);
            $this->savedAt = $now['uptime'];
        }

        return $this->state['elapsed'];
    }

    /**
     * @return ?float null while it is too early to tell how long the machine was off
     */
    private function trustedSecondsSinceLastCheck(array $now, bool $rebooted, bool $synchronized, ?float $trustedTime): ?float
    {
        if (!isset($this->state['bootId'], $this->state['wallTime'], $this->state['uptime'])) {
            return 0.0;
        }

        if (!$rebooted) {
            return max(0.0, min($now['wallTime'] - (float) $this->state['wallTime'], $now['uptime'] - (float) $this->state['uptime']));
        }

        if ($synchronized) {
            // Without a starting point NTP vouched for, the time off cannot be told: only this boot counts.
            return $trustedTime === null ? $now['uptime'] : max(0.0, $now['wallTime'] - $trustedTime);
        }

        if ($now['uptime'] < self::NTP_WAIT_SECONDS) {
            return null;
        }

        // NTP did not come: only the time since this boot counts.
        return $now['uptime'];
    }
}
