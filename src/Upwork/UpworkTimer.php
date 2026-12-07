<?php

declare(strict_types=1);

namespace WorkLog\Upwork;

use WorkLog\System\CommandRunner;

/**
 * Tells whether the Upwork desktop app is tracking time, by looking at the colour of its toggle.
 */
final readonly class UpworkTimer
{
    private const TRACKING_COLOR = '#10108A8A0000';

    // Window title => position of a pixel of the toggle inside that window.
    private const TOGGLE_POSITIONS = [
        'Time Tracker' => [305, 105],
        'Control Panel' => [40, 40],
    ];

    public function __construct(private CommandRunner $shell)
    {
    }

    public function isRunning(): bool
    {
        $processId = $this->shell->run('ps aux | pgrep upwork')->lines[0] ?? null;
        if (!$processId) {
            return false;
        }

        foreach (self::TOGGLE_POSITIONS as $windowTitle => [$x, $y]) {
            if ($this->isToggleOn((int) $processId, $windowTitle, $x, $y)) {
                return true;
            }
        }

        return false;
    }

    private function isToggleOn(int $processId, string $windowTitle, int $x, int $y): bool
    {
        $windowIds = $this->shell->run('xdotool search --name ' . escapeshellarg($windowTitle))->lines;

        if (count($windowIds) > 1) {
            $upworkWindowIds = $this->shell->run("xdotool search --pid $processId")->lines;
            $windowIds = array_intersect($windowIds, $upworkWindowIds);
        }

        $windowId = array_pop($windowIds);
        if ($windowId === null) {
            return false;
        }

        $command = 'import -silent -windowid ' . escapeshellarg($windowId) . " -crop 1x1+$x+$y txt:- | grep -oP '#[0-9A-Fa-f]{12}'";

        return $this->shell->run($command)->lastLine() === self::TRACKING_COLOR;
    }
}
