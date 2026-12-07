<?php

declare(strict_types=1);

namespace WorkLog\System;

final class AtomicFile
{
    /**
     * Writes through a temporary file in the same folder that is then renamed over the target,
     * so a reader never sees a half-written file.
     *
     * @return bool whether the file was written
     */
    public static function write(string $path, string $contents, int $mode = 0644): bool
    {
        $directory = dirname($path);
        if (!is_dir($directory) && !@mkdir($directory, 0755, true) && !is_dir($directory)) {
            return false;
        }

        // tempnam() falls back to the system temp folder when it cannot write here, and a rename
        // from there would not be atomic.
        $temporaryPath = @tempnam($directory, '.' . basename($path) . '.');
        if ($temporaryPath === false || dirname($temporaryPath) !== $directory) {
            if ($temporaryPath !== false) {
                @unlink($temporaryPath);
            }
            return false;
        }

        if (file_put_contents($temporaryPath, $contents) === false || !chmod($temporaryPath, $mode) || !rename($temporaryPath, $path)) {
            @unlink($temporaryPath);
            return false;
        }

        return true;
    }
}
