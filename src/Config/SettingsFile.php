<?php

declare(strict_types=1);

namespace WorkLog\Config;

use RuntimeException;
use stdClass;
use WorkLog\System\AtomicFile;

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

    /**
     * Sets one top-level key, merged into what it holds, and keeps the rest of the file as it is - its values, not
     * its spacing. The tracker reads the file again on every check, so the change applies within seconds.
     *
     * @param array<string, mixed> $values
     * @throws RuntimeException when the file cannot be read as JSON, or written
     */
    public function update(string $key, array $values): void
    {
        $contents = is_readable($this->path) ? file_get_contents($this->path) : false;
        // As objects, so that an empty {} stays one.
        $settings = $contents === false ? new stdClass() : json_decode($contents);
        if (!$settings instanceof stdClass) {
            throw new RuntimeException("$this->path is not a JSON object, so it was left as it is");
        }

        $current = isset($settings->$key) && $settings->$key instanceof stdClass ? $settings->$key : new stdClass();
        foreach ($values as $name => $value) {
            $current->$name = $value;
        }
        $settings->$key = $current;

        // It holds the database password: it keeps its permissions.
        $mode = $contents === false ? 0600 : fileperms($this->path) & 0777;
        $json = json_encode($settings, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
        if (!AtomicFile::write($this->path, $json . "\n", $mode)) {
            throw new RuntimeException("Could not write $this->path");
        }
    }
}
