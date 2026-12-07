<?php

declare(strict_types=1);

namespace WorkLog\Tracking;

use DateTimeImmutable;
use DateTimeZone;
use WorkLog\BootHistory\BootHistoryWatch;
use WorkLog\Config\Settings;
use WorkLog\Config\SettingsFile;
use WorkLog\Database\Database;
use WorkLog\Database\DatabaseException;
use WorkLog\Logging\ErrorReporter;
use WorkLog\System\TamperProtection;
use WorkLog\Upwork\UpworkReminder;

final readonly class ActivityTracker
{
    public function __construct(
        private SettingsFile $settingsFile,
        private TamperProtection $tamperProtection,
        private ActiveWindowResolver $activeWindows,
        private WindowDetailRepository $windowDetails,
        private ActivityLogRepository $activityLog,
        private UpworkReminder $upworkReminder,
        private BootHistoryWatch $bootHistoryWatch,
        private Database $database,
        private ErrorReporter $errors,
        private Stopwatch $stopwatch,
    ) {
    }

    public function run(): never
    {
        while (true) {
            $this->tick();
        }
    }

    public function tick(): void
    {
        $settings = $this->settingsFile->load();

        $this->tamperProtection->enforce();

        sleep($settings->refreshInterval());

        $now = new DateTimeImmutable('now', new DateTimeZone($settings->timezone()));
        $date = Workday::dateFor($now, $settings->workdayStart());

        try {
            $this->track($settings, $date);
            $this->bootHistoryWatch->check();
        } catch (DatabaseException $exception) {
            $this->errors->report($exception->getMessage());
        } finally {
            $this->database->disconnect();
        }
    }

    private function track(Settings $settings, string $date): void
    {
        $window = $this->activeWindows->resolve($settings);
        if ($window === null) {
            return;
        }

        $details = $window->details;
        $stored = $this->windowDetails->findMatching($details);
        if ($stored === null) {
            $details->id = $this->windowDetails->insert($details);
        } else {
            // The stored row may know more, such as a project that was assigned by hand. It also brings its id.
            $details->fillBlanksFrom($stored);
        }

        $activityLogId = $this->activityLog->findId($details->id, $date);

        // Time is only taken off the stopwatch once the lookups worked: after a failed attempt
        // it stays there and goes to the next window that can be logged.
        $seconds = $this->stopwatch->lap();

        $this->upworkReminder->check($details->projectId, $window->applicationPath, $settings);

        if ($activityLogId === null) {
            $this->activityLog->create($details->id, $date, $seconds);
            return;
        }

        $this->activityLog->addSeconds($activityLogId, $seconds);
    }
}
