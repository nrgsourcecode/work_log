<?php

declare(strict_types=1);

namespace WorkLog\Screenshots;

use DateTimeImmutable;
use DateTimeZone;
use RuntimeException;
use WorkLog\Database\Database;

/**
 * The screenshots, as lossless WebP files in a folder only you can read, with an index (screenshots.sqlite) of
 * when each was taken, of which window, and its SHA-256. The limits delete files, never index rows: a deleted
 * screenshot's hash still shows what it was, for the signed tracking to vouch for.
 */
final readonly class ScreenshotStore
{
    private const INDEX = 'screenshots.sqlite';

    private const SCHEMA = [
        <<<'SQL'
            CREATE TABLE IF NOT EXISTS screenshots (
                id INTEGER NOT NULL PRIMARY KEY,
                -- Seconds since the epoch
                taken_at REAL NOT NULL,
                -- The focused window's row in the work log's window_details table
                window_detail_id INTEGER NULL,
                -- The WebP file, relative to the folder
                file TEXT NOT NULL,
                -- Of the file, hex encoded
                sha256 TEXT NOT NULL,
                bytes INTEGER NOT NULL,
                width INTEGER NOT NULL,
                height INTEGER NOT NULL,
                -- When the limits deleted the file, in seconds since the epoch; the row stays
                deleted_at REAL NULL
            )
            SQL,
        'CREATE INDEX IF NOT EXISTS screenshots_kept ON screenshots (deleted_at, taken_at)',
    ];

    public function __construct(private string $directory)
    {
    }

    public function directory(): string
    {
        return $this->directory;
    }

    /**
     * Keeps a screenshot as lossless WebP: every character stays readable, at about the size of a lossy one.
     *
     * @param string $pngPath left as it is: the caller deletes it
     * @param float $takenAt seconds since the epoch
     * @param string $timezone for the folders it is filed under, one per day
     * @return int its id
     */
    public function add(string $pngPath, ?int $windowDetailId, float $takenAt, string $timezone): int
    {
        $image = @imagecreatefrompng($pngPath);
        if ($image === false) {
            throw new RuntimeException("Not a PNG: $pngPath");
        }
        imagesavealpha($image, true);
        [$width, $height] = [imagesx($image), imagesy($image)];

        $this->makeDirectory($this->directory);
        $temporaryPath = tempnam($this->directory, '.screenshot-');
        if ($temporaryPath === false || !imagewebp($image, $temporaryPath, IMG_WEBP_LOSSLESS)) {
            if ($temporaryPath !== false) {
                @unlink($temporaryPath);
            }
            throw new RuntimeException("Could not write a screenshot to $this->directory");
        }

        $hash = (string) hash_file('sha256', $temporaryPath);
        $bytes = (int) filesize($temporaryPath);
        $time = (new DateTimeImmutable('@' . (int) $takenAt))->setTimezone(new DateTimeZone($timezone));
        $file = $time->format('Y/m/d/His') . '-' . substr($hash, 0, 12) . '.webp';
        $this->makeDirectory(dirname("$this->directory/$file"));
        if (!chmod($temporaryPath, 0600) || !rename($temporaryPath, "$this->directory/$file")) {
            @unlink($temporaryPath);
            throw new RuntimeException("Could not write a screenshot to $this->directory/$file");
        }

        return $this->index()->insert(
            'INSERT INTO screenshots (taken_at, window_detail_id, file, sha256, bytes, width, height) VALUES (?, ?, ?, ?, ?, ?, ?)',
            [$takenAt, $windowDetailId, $file, $hash, $bytes, $width, $height]
        );
    }

    /**
     * Deletes the screenshots outside the limits: older than they keep, then the oldest until the rest fit.
     *
     * @param float $now seconds since the epoch
     * @param string $timezone what a month is counted in
     * @param bool $dryRun only say what it would delete
     * @return array{count: int, bytes: int, from: ?float, to: ?float} what it deleted, or would: how many, how
     *     much, and when the first and the last of them were taken
     */
    public function prune(ScreenshotLimits $limits, float $now, string $timezone, bool $dryRun = false): array
    {
        $deleted = ['count' => 0, 'bytes' => 0, 'from' => null, 'to' => null];
        if (!is_file("$this->directory/" . self::INDEX)) {
            return $deleted;
        }

        $cutoff = (float) (new DateTimeImmutable('@' . (int) $now))
            ->setTimezone(new DateTimeZone($timezone))
            ->modify("-{$limits->keepMonths} months")
            ->getTimestamp();

        $database = $this->index();
        $kept = $database->select('SELECT id, file, bytes, taken_at FROM screenshots WHERE deleted_at IS NULL ORDER BY taken_at, id');
        $remaining = array_sum(array_column($kept, 'bytes'));
        $doomed = [];
        foreach ($kept as $row) {
            if ((float) $row['taken_at'] >= $cutoff && $remaining <= $limits->maxBytes()) {
                break;
            }
            $doomed[] = $row;
            $remaining -= (int) $row['bytes'];
        }

        if ($doomed !== []) {
            $deleted = [
                'count' => count($doomed),
                'bytes' => array_sum(array_column($doomed, 'bytes')),
                'from' => (float) $doomed[0]['taken_at'],
                'to' => (float) end($doomed)['taken_at'],
            ];
        }
        if ($dryRun || $doomed === []) {
            return $deleted;
        }

        $database->transaction(static function (Database $database) use ($doomed, $now): void {
            foreach ($doomed as $row) {
                $database->execute('UPDATE screenshots SET deleted_at = ? WHERE id = ?', [$now, $row['id']]);
            }
        });
        foreach ($doomed as $row) {
            @unlink("$this->directory/{$row['file']}");
        }
        $this->removeEmptyDirectories();

        return $deleted;
    }

    /**
     * @return array{count: int, bytes: int, oldest: ?float, newest: ?float, deleted: int} the screenshots kept: how
     *     many, how much, when the oldest and the newest were taken; and how many the limits deleted so far
     */
    public function usage(): array
    {
        if (!is_file("$this->directory/" . self::INDEX)) {
            return ['count' => 0, 'bytes' => 0, 'oldest' => null, 'newest' => null, 'deleted' => 0];
        }

        $row = $this->index()->select(
            'SELECT COUNT(*) AS count, COALESCE(SUM(bytes), 0) AS bytes, MIN(taken_at) AS oldest, MAX(taken_at) AS newest,
                (SELECT COUNT(*) FROM screenshots WHERE deleted_at IS NOT NULL) AS deleted
             FROM screenshots WHERE deleted_at IS NULL'
        )[0];

        return [
            'count' => (int) $row['count'],
            'bytes' => (int) $row['bytes'],
            'oldest' => $row['oldest'] === null ? null : (float) $row['oldest'],
            'newest' => $row['newest'] === null ? null : (float) $row['newest'],
            'deleted' => (int) $row['deleted'],
        ];
    }

    private function index(): Database
    {
        $this->makeDirectory($this->directory);
        $path = "$this->directory/" . self::INDEX;
        $database = Database::sqlite($path, true);
        foreach (self::SCHEMA as $statement) {
            $database->execute($statement);
        }
        chmod($path, 0600);

        return $database;
    }

    private function makeDirectory(string $path): void
    {
        // Only you: the screenshots show whatever was on screen.
        if (!is_dir($path) && !@mkdir($path, 0700, true) && !is_dir($path)) {
            throw new RuntimeException("Could not make $path");
        }
    }

    /**
     * The year, month and day folders the deleted screenshots leave empty.
     */
    private function removeEmptyDirectories(): void
    {
        foreach (glob("$this->directory/[0-9][0-9][0-9][0-9]/[0-9][0-9]/[0-9][0-9]", GLOB_ONLYDIR) ?: [] as $day) {
            @rmdir($day);
        }
        foreach (glob("$this->directory/[0-9][0-9][0-9][0-9]/[0-9][0-9]", GLOB_ONLYDIR) ?: [] as $month) {
            @rmdir($month);
        }
        foreach (glob("$this->directory/[0-9][0-9][0-9][0-9]", GLOB_ONLYDIR) ?: [] as $year) {
            @rmdir($year);
        }
    }
}
