<?php

declare(strict_types=1);

namespace WorkLog\System;

use WorkLog\Logging\Logger;

/**
 * Powers the machine off when the process is stopped by hand instead of by a system shutdown.
 */
final readonly class ShutdownGuard
{
    private const SIGNALS = [SIGINT, SIGTERM, SIGHUP];

    public function __construct(private CommandRunner $shell, private Logger $logger)
    {
    }

    public function install(): void
    {
        pcntl_async_signals(true);

        foreach (self::SIGNALS as $signal) {
            pcntl_signal($signal, function (int $signal): never {
                $this->handleSignal($signal);
                exit;
            });
        }
    }

    public function handleSignal(int $signal): void
    {
        $this->logger->log('signal', "Caught signal: $signal");

        $parentProcessId = posix_getppid();
        $parentCommand = trim($this->shell->run("ps -p $parentProcessId -o comm= 2>/dev/null")->lastLine());

        if ($parentCommand !== 'bash') {
            $this->checkSystemStatus();
        }
    }

    private function checkSystemStatus(): void
    {
        $systemStatus = $this->shell->run('systemctl is-system-running')->lastLine();

        // "degraded" is a running system with at least one failed unit, so it is not shutting down either.
        if (in_array($systemStatus, ['running', 'degraded'], true)) {
            $this->logger->log('system_status', "Service was stopped manually by the user, system_status: $systemStatus.");
            $this->shell->run('shutdown -h now');
            return;
        }

        $this->logger->log('system_status', "Service is stopping due to system shutdown or reboot, system_status: $systemStatus.");
    }
}
