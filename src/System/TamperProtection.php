<?php

declare(strict_types=1);

namespace WorkLog\System;

/**
 * Keeps the site blocker service enabled and running.
 */
final readonly class TamperProtection
{
    private const SITE_BLOCKER_SERVICE = 'site-blocker.service';

    public function __construct(private CommandRunner $shell)
    {
    }

    public function enforce(): void
    {
        $this->ensureSiteBlocker('is-enabled', 'enabled', 'enable');
        $this->ensureSiteBlocker('is-active', 'active', 'start');
    }

    private function ensureSiteBlocker(string $check, string $expected, string $fix): void
    {
        $status = $this->shell->run("systemctl $check " . self::SITE_BLOCKER_SERVICE . ' 2>/dev/null');
        if ($status->succeeded() && trim($status->output()) === $expected) {
            return;
        }

        $this->shell->run("sudo /usr/bin/systemctl $fix " . self::SITE_BLOCKER_SERVICE . ' 2>/dev/null');
    }
}
