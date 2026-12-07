<?php

declare(strict_types=1);

namespace WorkLog\Desktop;

use WorkLog\System\CommandRunner;

/**
 * Switches the GNOME Shell theme between the regular one and the red "something needs attention" one.
 */
final readonly class ShellTheme
{
    private const SETTING = 'org.gnome.shell.extensions.user-theme name';

    public function __construct(private CommandRunner $shell)
    {
    }

    /**
     * @return bool whether the theme had to be changed
     */
    public function showAlert(bool $alert): bool
    {
        $currentTheme = trim($this->shell->run('gsettings get ' . self::SETTING)->lastLine(), "'");
        $newTheme = 'work-log-' . ($alert ? 'error' : 'regular');

        if ($currentTheme === $newTheme) {
            return false;
        }

        $this->shell->run('gsettings set ' . self::SETTING . " \"'$newTheme'\"");

        return true;
    }
}
