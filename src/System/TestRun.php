<?php

declare(strict_types=1);

namespace WorkLog\System;

use Closure;
use WorkLog\Chrome\BridgeServer;
use WorkLog\Config\SettingsFile;
use WorkLog\Database\Database;
use WorkLog\Tracking\ActivityTracker;

/**
 * The work log in test mode - php work-log-test.php - to try a change on a copy of the code before it is installed.
 * It tracks into a test database, keeps its screenshots apart, and serves its pages on a port of its own.
 *
 * It leaves out what the installed work log already does, and what a second copy would only get in the way of:
 * powering the machine off when stopped, keeping the site blocker running, the Upwork timer reminder, and the boot
 * history watch. Stopped, it just ends, and takes its page server with it.
 */
final readonly class TestRun
{
    /** The installed work log's server has 9876, from setup/chrome-extension/config.json. */
    public const PORT = 9877;

    /**
     * @param Closure(): ActivityTracker $tracker made only once the database was checked
     */
    public function __construct(
        private SettingsFile $settingsFile,
        private BridgeServer $pageServer,
        private Closure $tracker,
    ) {
    }

    public function run(): never
    {
        $database = (string) ($this->settingsFile->load()->database()['database'] ?? '');
        if (!Database::isTestDatabase($database)) {
            fwrite(STDERR, "The test mode only uses a database whose name ends in _test, such as work_log_test.\n"
                . "{$this->settingsFile->path} names \"$database\": point its db.database at a test database.\n");
            exit(1);
        }

        pcntl_async_signals(true);
        foreach ([SIGINT, SIGTERM, SIGHUP] as $signal) {
            // exit() runs the shutdown functions, which stop the page server.
            pcntl_signal($signal, static fn (): never => exit(0));
        }

        $serverId = $this->pageServer->start();
        register_shutdown_function(static function () use ($serverId): void {
            if ($serverId !== null) {
                posix_kill($serverId, SIGTERM);
            }
        });

        usleep(300_000);
        $address = $this->pageServer->address();
        if ($serverId === null || !posix_kill($serverId, 0)) {
            fwrite(STDERR, "The page server did not start: is $address taken?\n");
        }

        echo "Test mode: tracking into $database. Screenshots page: $address/screenshots.php. Ctrl+C stops it.\n";

        ($this->tracker)()->run();
    }
}
