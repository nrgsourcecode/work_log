<?php

declare(strict_types=1);

namespace WorkLog\System;

use RuntimeException;

/**
 * A JSON object kept in a file.
 */
final readonly class JsonFile
{
    public function __construct(public string $path)
    {
    }

    /**
     * @return array<mixed> an empty array when the file is missing or does not hold a JSON object
     */
    public function read(): array
    {
        $contents = is_readable($this->path) ? file_get_contents($this->path) : false;
        $data = $contents === false ? null : json_decode($contents, true);

        return is_array($data) ? $data : [];
    }

    public function write(array $data): void
    {
        $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);

        if (!AtomicFile::write($this->path, $json . "\n")) {
            throw new RuntimeException("Could not write $this->path");
        }
    }
}
