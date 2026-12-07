<?php

declare(strict_types=1);

namespace WorkLog\Desktop;

use WorkLog\Logging\ErrorReporter;
use WorkLog\System\CommandRunner;

/**
 * Windows reported by the "Window Calls" GNOME Shell extension.
 */
final readonly class WindowList
{
    private const COMMAND = 'gdbus call --session --dest org.gnome.Shell --object-path /org/gnome/Shell/Extensions/Windows --method org.gnome.Shell.Extensions.Windows.List 2>/dev/null';

    public function __construct(private CommandRunner $shell, private ErrorReporter $errors)
    {
    }

    public function focusedWindow(): ?FocusedWindow
    {
        $focused = array_find(
            $this->all() ?? [],
            static fn (mixed $window): bool => is_array($window) && ($window['focus'] ?? false) == 1
        );

        if (empty($focused)) {
            return null;
        }

        return new FocusedWindow((int) ($focused['pid'] ?? 0), (string) ($focused['title'] ?? ''));
    }

    private function all(): ?array
    {
        $result = $this->shell->run(self::COMMAND);
        if (!$result->succeeded()) {
            return null;
        }

        $output = $result->output();
        if (strlen($output) < 5) {
            $this->errors->report("Window list command output too short $output");
            return null;
        }

        // The output is a one-string tuple, ('[...]',) - the string holds the JSON list of windows.
        $windows = json_decode(GVariant::unescape(substr($output, 2, -3)), true);
        if (!is_array($windows)) {
            $this->errors->report("Failed to decode JSON from window list\nCommand output: $output\nError: " . json_last_error_msg());
            return null;
        }

        return $windows;
    }
}
