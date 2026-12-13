<?php

declare(strict_types=1);

namespace WorkLog\Screenshots;

use RuntimeException;
use WorkLog\Desktop\GVariant;
use WorkLog\System\CommandRunner;

/**
 * Screenshots of the focused window, from the "Work Log Screenshot" GNOME Shell extension
 * (setup/gnome-extension): on Wayland, only GNOME Shell itself can take them.
 */
final readonly class ScreenshotCamera
{
    private const OBJECT = '--dest org.gnome.Shell --object-path /org/gnome/Shell/Extensions/WorkLogScreenshot';
    private const INTERFACE = 'org.gnome.Shell.Extensions.WorkLogScreenshot';
    private const NOT_RUNNING = 'The Work Log Screenshot extension is not running: install it with bash setup/install-screenshot-extension.sh, then log out and back in.';

    /**
     * @param string $runtimeDirectory $XDG_RUNTIME_DIR, where the extension writes the screenshot
     */
    public function __construct(private CommandRunner $shell, private string $runtimeDirectory)
    {
    }

    /**
     * @return ?string the path of a PNG of the focused window, which the caller deletes; null while the screen is
     *     locked or no window has the focus
     * @throws RuntimeException when the extension is not running, or fails
     */
    public function focusedWindow(): ?string
    {
        $result = $this->shell->run('gdbus call --session ' . self::OBJECT . ' --method ' . self::INTERFACE . '.FocusedWindow 2>&1');
        if (!$result->succeeded()) {
            $output = $result->output();
            if (str_contains($output, 'UnknownMethod') || str_contains($output, 'UnknownObject') || str_contains($output, 'does not exist')) {
                throw new RuntimeException(self::NOT_RUNNING);
            }
            // The extension's own answers for these (setup/gnome-extension/.../extension.js).
            if (str_contains($output, 'The screen is locked') || str_contains($output, 'No window has the focus')) {
                return null;
            }
            // Error: GDBus.Error:org.gnome.Shell.Extensions.WorkLogScreenshot.Error: what went wrong
            throw new RuntimeException('No screenshot: ' . preg_replace('/^Error: GDBus\.Error:[\w.]+:\s*/', '', $output));
        }

        $path = GVariant::firstString($result->output()) ?? '';
        // Only a file the extension could have written: anything else is not read, nor deleted.
        if (dirname($path) !== rtrim($this->runtimeDirectory, '/') || !preg_match('/^work-log-screenshot-[0-9a-f-]+\.png$/', basename($path)) || !is_file($path)) {
            throw new RuntimeException("The extension answered with an unexpected path: $path");
        }

        return $path;
    }

    public function available(): bool
    {
        $result = $this->shell->run('gdbus introspect --session ' . self::OBJECT . ' 2>/dev/null');

        return $result->succeeded() && str_contains($result->output(), self::INTERFACE);
    }
}
