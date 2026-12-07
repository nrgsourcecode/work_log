<?php

declare(strict_types=1);

namespace WorkLog\Upwork;

use WorkLog\Config\Settings;
use WorkLog\Desktop\Notifier;
use WorkLog\Desktop\ShellTheme;

/**
 * Reminds to start or stop the Upwork timer when it does not fit the project being worked on.
 */
final readonly class UpworkReminder
{
    public function __construct(
        private UpworkTimer $timer,
        private ShellTheme $theme,
        private Notifier $notifier,
    ) {
    }

    public function check(?int $projectId, string $applicationPath, Settings $settings): void
    {
        if ($projectId === null || str_contains($applicationPath, 'Upwork/upwork')) {
            return;
        }

        $shouldBeRunning = in_array($projectId, $settings->upworkEnabledProjectIds());
        $isRunning = $this->timer->isRunning();

        $reminder = null;
        $icon = null;

        if ($shouldBeRunning && !$isRunning) {
            $reminder = 'Start upwork timer';
            $icon = 'start';
        } elseif (!$shouldBeRunning && $isRunning) {
            $reminder = 'Stop upwork timer';
            $icon = 'stop';
        }

        $themeChanged = $this->theme->showAlert($reminder !== null);

        if ($reminder === null || !$themeChanged) {
            return;
        }

        $this->notifier->notify($reminder, null, $icon);
    }
}
