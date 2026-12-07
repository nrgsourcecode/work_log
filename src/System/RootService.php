<?php

declare(strict_types=1);

namespace WorkLog\System;

use WorkLog\BootHistory\BootRecorder;
use WorkLog\Logging\Logger;
use WorkLog\SiteBlocker\SiteBlocker;

/**
 * The service that runs as root (site-blocker.service): every few seconds, it enforces the blocks and
 * records the current boot.
 */
final readonly class RootService
{
    private const CHECK_INTERVAL_SECONDS = 3;

    public function __construct(private SiteBlocker $siteBlocker, private BootRecorder $bootRecorder, private Logger $logger)
    {
    }

    public function run(): never
    {
        while (true) {
            if ($this->siteBlocker->tick()) {
                // Exits before loading anything else: the code it was started from has just been replaced.
                $this->logger->log('update', 'A staged version of the site blocker went live; exiting so that systemd starts it', true);
                exit(0);
            }

            $this->bootRecorder->tick();
            sleep(self::CHECK_INTERVAL_SECONDS);
        }
    }
}
