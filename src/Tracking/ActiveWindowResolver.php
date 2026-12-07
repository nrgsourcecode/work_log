<?php

declare(strict_types=1);

namespace WorkLog\Tracking;

use WorkLog\Accessibility\AddUserDialogGuard;
use WorkLog\Config\Settings;
use WorkLog\Desktop\IdleMonitor;
use WorkLog\Desktop\WindowList;
use WorkLog\Logging\ErrorReporter;
use WorkLog\System\ProcessList;
use WorkLog\Tracking\Handler\WindowHandler;

/**
 * Works out what is on screen right now and what it counts towards.
 */
final readonly class ActiveWindowResolver
{
    private const SETTINGS_APPLICATION_PATH = '/usr/bin/gnome-control-center';
    private const SETTINGS_WINDOW_TITLE = 'Settings';

    /**
     * @param list<WindowHandler> $handlers only the first one that supports the application is used
     */
    public function __construct(
        private WindowList $windows,
        private IdleMonitor $idleMonitor,
        private ProcessList $processes,
        private ApplicationRepository $applications,
        private PatternRepository $patterns,
        private AddUserDialogGuard $addUserDialogGuard,
        private array $handlers,
        private ErrorReporter $errors,
    ) {
    }

    public function resolve(Settings $settings): ?ActiveWindow
    {
        $focusedWindow = $this->windows->focusedWindow();
        if ($focusedWindow === null || $this->idleMonitor->idleSeconds() > $settings->idleTimeoutSeconds()) {
            return new ActiveWindow(WindowDetails::idle());
        }

        $applicationPath = $this->processes->executablePath($focusedWindow->processId);
        if ($applicationPath === null) {
            $this->errors->report('Failed to get application details for process id ' . $focusedWindow->processId);
            return null;
        }

        $details = new WindowDetails(applicationId: $this->applications->idForPath($applicationPath));
        $patterns = $this->patterns->forApplication($applicationPath);

        $details->windowTitle = WindowTitle::normalize($focusedWindow->title);

        if ($applicationPath === self::SETTINGS_APPLICATION_PATH && $details->windowTitle === self::SETTINGS_WINDOW_TITLE) {
            $this->addUserDialogGuard->closeIfOpen($focusedWindow->processId);
        }

        foreach ($this->handlers as $handler) {
            if ($handler->supports($applicationPath)) {
                $handler->handle($details);
                break;
            }
        }

        foreach ($patterns as $pattern) {
            if ($pattern->matches($details)) {
                $pattern->applyTo($details);
                break;
            }
        }

        return new ActiveWindow($details, $applicationPath);
    }
}
