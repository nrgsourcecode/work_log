<?php

declare(strict_types=1);

namespace WorkLog\Desktop;

use WorkLog\System\CommandRunner;

final readonly class Notifier
{
    public function __construct(private CommandRunner $shell)
    {
    }

    public function notify(string $title, ?string $subtitle = null, ?string $icon = null): void
    {
        $command = 'notify-send -h int:transient:1';

        if ($icon) {
            $command .= ' -i ' . $this->quote("media-playback-$icon");
        }

        $command .= ' ' . $this->quote($title);
        if ($subtitle !== null) {
            $command .= ' ' . $this->quote($subtitle);
        }

        $this->shell->run($command . ' &');

        if (!$icon) {
            return;
        }

        $sound = $icon === 'start' ? 'complete' : 'power-unplug';
        $this->shell->run("paplay /usr/share/sounds/freedesktop/stereo/$sound.oga &");
    }

    private function quote(string $text): string
    {
        return escapeshellarg(str_replace("\0", '', $text));
    }
}
