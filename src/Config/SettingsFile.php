<?php

declare(strict_types=1);

namespace WorkLog\Config;

final readonly class SettingsFile
{
    public function __construct(public string $path)
    {
    }

    public function load(): Settings
    {
        $contents = is_readable($this->path) ? file_get_contents($this->path) : false;
        $values = $contents === false ? null : json_decode($contents, true);

        return new Settings(is_array($values) ? $values : []);
    }
}
