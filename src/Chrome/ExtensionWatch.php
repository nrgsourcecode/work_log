<?php

declare(strict_types=1);

namespace WorkLog\Chrome;

use WorkLog\Desktop\Notifier;
use WorkLog\System\Clock;

/**
 * Notifies while Chrome has the focus but the extension has stopped reporting: it is not loaded
 * (an unpacked extension disappears when its folder is moved or deleted), it has crashed, or the
 * bridge server is not running. Without it, the time spent in Chrome is logged without its url.
 *
 * The extension reports every half minute even when nothing changes, with the time it sent the
 * report, so a report a minute and a half old means something is wrong.
 */
final class ExtensionWatch
{
    private const STALE_AFTER_SECONDS = 90;

    // A report can be late for a moment with nothing wrong: right after a resume from suspend, or
    // while Chrome is starting. Only a gap that lasts this long is reported.
    private const GRACE_SECONDS = 60;

    private const REMIND_AFTER_SECONDS = 1800;

    private ?float $staleSince = null;
    private ?float $notifiedAt = null;

    public function __construct(
        private readonly Clock $clock,
        private readonly Notifier $notifier,
        private readonly string $extensionPath,
    ) {
    }

    /**
     * Called while a Chrome window has the focus.
     *
     * @param TabState|null $tab the last report; null when none has come since the computer started,
     *                           as the temporary folder it is kept in is emptied at boot
     */
    public function check(?TabState $tab): void
    {
        $now = $this->clock->uptime();

        if ($this->isFresh($tab)) {
            $this->staleSince = null;
            $this->notifiedAt = null;
            return;
        }

        $this->staleSince ??= $now;
        if ($now - $this->staleSince < self::GRACE_SECONDS) {
            return;
        }

        if ($this->notifiedAt !== null && $now - $this->notifiedAt < self::REMIND_AFTER_SECONDS) {
            return;
        }

        $this->notifiedAt = $now;

        if ($tab !== null && $tab->sentAt === null) {
            // An older version: its urls are still right, but it cannot be watched.
            $this->notifier->notify('Chrome extension is out of date', 'Reload it on chrome://extensions, from ' . $this->extensionPath, 'error');
            return;
        }

        $this->notifier->notify('Chrome is not being tracked', $this->explanation($tab), 'error');
    }

    private function isFresh(?TabState $tab): bool
    {
        if ($tab?->sentAt === null) {
            return false;
        }

        // Either way: a clock set back must not make an old report look new for as long as it was set back.
        return abs($this->clock->wallTime() - $tab->sentAt) <= self::STALE_AFTER_SECONDS;
    }

    private function explanation(?TabState $tab): string
    {
        $problem = $tab === null
            ? 'The extension has not reported since the computer started, so Chrome time is logged as PRIVATE_BROWSING.'
            : sprintf(
                'The extension has not reported for %d minutes, so Chrome time is logged under the last tab it reported.',
                intdiv((int) abs($this->clock->wallTime() - $tab->sentAt), 60)
            );

        return $problem . "\nLoad it on chrome://extensions (Load unpacked) from " . $this->extensionPath;
    }
}
