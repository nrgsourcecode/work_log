<?php

declare(strict_types=1);

namespace WorkLog\SiteBlocker;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;
use Throwable;
use WorkLog\System\AtomicFile;
use WorkLog\System\CommandRunner;
use WorkLog\System\JsonFile;

/**
 * New versions of the site blocker wait as long as unblocking does, so that installing an
 * edited copy is no shortcut around the cooling-off.
 *
 * The service runs <install>/current, which is kept immutable. The installer puts a new version
 * in <install>/pending; once that folder has stayed unchanged for the delay, it replaces current.
 *
 * The systemd unit comes with the code and waits along with it: the one in current is installed,
 * and put back if it is edited. One that was deleted is left deleted - that is how the remove
 * script retires the service.
 *
 * A version with symbolic links is refused: a link could point root at a file anyone can change.
 */
final readonly class StagedUpdate
{
    public function __construct(
        private CommandRunner $shell,
        private JsonFile $file,
        private string $installPath,
        private float $delaySeconds,
        private ?string $unitPath = null,
    ) {
    }

    /**
     * @param float $elapsed trusted seconds, from TrustedClock
     * @return bool whether a new version went live - the process then has to exit, so that systemd starts the new one
     */
    public function promoteIfDue(float $elapsed): bool
    {
        $current = $this->installPath . '/current';
        $pending = $this->installPath . '/pending';

        $this->setImmutable($current, true);
        $this->installUnit($current);

        if (!is_dir($pending)) {
            if ($this->file->read() !== []) {
                $this->file->write([]);
            }
            return false;
        }

        $links = self::symbolicLinks($pending);
        if ($links !== []) {
            throw new RuntimeException("Not taking $pending: symbolic links are not allowed (" . implode(', ', $links) . ')');
        }

        $checksum = self::checksum($pending);
        $state = $this->file->read();

        // A new or changed version: the wait starts again.
        if (($state['checksum'] ?? null) !== $checksum || !is_numeric($state['stagedAt'] ?? null)) {
            $this->file->write(['checksum' => $checksum, 'stagedAt' => $elapsed]);
            return false;
        }

        if ($elapsed - (float) $state['stagedAt'] < $this->delaySeconds) {
            return false;
        }

        return $this->promote($current, $pending);
    }

    public static function checksum(string $directory): string
    {
        $files = [];
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS));

        /** @var SplFileInfo $file */
        foreach ($iterator as $file) {
            $files[substr($file->getPathname(), strlen($directory) + 1)] = hash_file('sha256', $file->getPathname()) ?: 'unreadable';
        }

        ksort($files, SORT_STRING);

        return hash('sha256', (string) json_encode($files));
    }

    private function promote(string $current, string $pending): bool
    {
        $retired = $this->installPath . '/retired';
        $this->remove($retired);

        $this->setImmutable($current, false);
        if (!rename($current, $retired)) {
            $this->setImmutable($current, true);
            return false;
        }

        if (!rename($pending, $current)) {
            rename($retired, $current);
            $this->setImmutable($current, true);
            return false;
        }

        $this->setImmutable($current, true);
        $this->remove($retired);
        $this->file->write([]);

        try {
            $this->installUnit($current);
        } catch (Throwable) {
            // The new version is live either way: after the restart, every check tries the unit again and reports it.
        }

        return true;
    }

    /**
     * @return list<string> the symbolic links in the folder, relative to it
     */
    public static function symbolicLinks(string $directory): array
    {
        $links = [];
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);

        /** @var SplFileInfo $file */
        foreach ($iterator as $file) {
            if ($file->isLink()) {
                $links[] = substr($file->getPathname(), strlen($directory) + 1);
            }
        }

        sort($links);

        return $links;
    }

    private function installUnit(string $current): void
    {
        if ($this->unitPath === null || !is_file($this->unitPath)) {
            return;
        }

        $unit = @file_get_contents($current . '/' . basename($this->unitPath));
        if ($unit === false || $unit === @file_get_contents($this->unitPath)) {
            return;
        }

        if (!AtomicFile::write($this->unitPath, $unit, 0644)) {
            throw new RuntimeException("Could not write $this->unitPath");
        }

        $this->shell->run('/usr/bin/systemctl daemon-reload 2>/dev/null');
    }

    private function setImmutable(string $path, bool $immutable): void
    {
        if (is_dir($path)) {
            $this->shell->run('/usr/bin/chattr -R ' . ($immutable ? '+i' : '-i') . ' ' . escapeshellarg($path) . ' 2>/dev/null');
        }
    }

    private function remove(string $path): void
    {
        if (!is_dir($path)) {
            return;
        }

        $this->setImmutable($path, false);

        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);

        /** @var SplFileInfo $file */
        foreach ($iterator as $file) {
            $file->isDir() && !$file->isLink() ? @rmdir($file->getPathname()) : @unlink($file->getPathname());
        }

        @rmdir($path);
    }
}
