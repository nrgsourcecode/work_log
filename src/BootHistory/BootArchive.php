<?php

declare(strict_types=1);

namespace WorkLog\BootHistory;

use Throwable;
use WorkLog\Database\Database;

/**
 * A backup of what the system log said about every boot, for when journald has deleted it: the log keeps 4 GB,
 * about five months here, and then deletes its oldest files. The root service adds every finished boot once, while
 * the log still holds all of it, to the boot history's SQLite file, next to the boots table, which only root can
 * write and anyone can read.
 *
 * Each row is signed and holds the hash of the row before it, like the boots table, so a row changed or taken out
 * of the middle shows. Rows deleted from the end do not, but that takes root, as signing a row by hand does.
 * It is a copy of the log, not the log: once the log has deleted a boot, what the archive says about it is only as
 * trustworthy as its signature.
 */
final readonly class BootArchive
{
    // Changed rows are listed one by one up to this many; more than that is one line.
    private const MAX_LISTED_CHANGED = 3;

    private const SCHEMA = <<<'SQL'
        CREATE TABLE IF NOT EXISTS boot_archive (
            id INTEGER NOT NULL PRIMARY KEY,
            boot_id TEXT NOT NULL UNIQUE,
            -- Microseconds since the epoch, by the clock as it was (realtime), or since the boot started (monotonic)
            first_entry_realtime_usec INTEGER NOT NULL,
            first_entry_monotonic_usec INTEGER NOT NULL,
            last_entry_realtime_usec INTEGER NOT NULL,
            -- The time NTP first set the clock to, and the uptime then; NULL when it did not in that boot
            sync_realtime_usec INTEGER NULL,
            sync_boottime_usec INTEGER NULL,
            -- systemd's "Startup finished in 7.966s (firmware) + 3.223s (loader) + ..." entry, and its parts
            startup_realtime_usec INTEGER NULL,
            startup_monotonic_usec INTEGER NULL,
            startup_message TEXT NULL,
            firmware_usec INTEGER NULL,
            loader_usec INTEGER NULL,
            kernel_usec INTEGER NULL,
            initrd_usec INTEGER NULL,
            userspace_usec INTEGER NULL,
            total_usec INTEGER NULL,
            -- Worked out from the above, as the boots table records it
            linux_started_at_usec INTEGER NOT NULL,
            firmware_ms INTEGER NULL,
            pressed_at_usec INTEGER NOT NULL,
            confirmed INTEGER NOT NULL,
            start_lost INTEGER NOT NULL,
            recorded_at TEXT NOT NULL,
            previous_hash TEXT NOT NULL,
            hash TEXT NOT NULL,
            signature TEXT NOT NULL
        )
        SQL;

    /**
     * @param string $path the boot history's SQLite file
     */
    public function __construct(private string $path, private BootSignature $signature)
    {
    }

    /**
     * Adds the boots it does not have yet. Only root can: the file and its directory are root's.
     *
     * @param list<BootFacts> $boots
     * @param float $now seconds since the epoch
     * @return int how many it added
     */
    public function add(array $boots, float $now): int
    {
        $columns = ['id', ...BootFacts::FIELDS, 'recorded_at', 'previous_hash', 'hash', 'signature'];
        $insert = sprintf('INSERT INTO boot_archive (%s) VALUES (%s)', implode(', ', $columns), implode(', ', array_fill(0, count($columns), '?')));
        $recordedAt = BootRecord::formatTime($now);

        $added = Database::sqlite($this->path, true)->transaction(function (Database $database) use ($boots, $insert, $recordedAt): int {
            $database->execute(self::SCHEMA);
            $archived = array_flip(array_column($database->select('SELECT boot_id FROM boot_archive'), 'boot_id'));
            $last = $database->select('SELECT id, hash FROM boot_archive ORDER BY id DESC LIMIT 1')[0] ?? null;
            [$id, $previousHash] = $last === null ? [0, BootChain::FIRST_PREVIOUS_HASH] : [(int) $last['id'], (string) $last['hash']];

            $added = 0;
            foreach ($boots as $boot) {
                if (isset($archived[$boot->bootId])) {
                    continue;
                }
                $id++;
                $message = self::message($id, $boot, $recordedAt, $previousHash);
                $hash = hash('sha256', $message);
                // PDO would bind false as an empty string.
                $values = array_map(static fn (mixed $value): mixed => is_bool($value) ? (int) $value : $value, array_values($boot->toArray()));
                $database->execute($insert, [$id, ...$values, $recordedAt, $previousHash, $hash, $this->signature->sign($message)]);
                $previousHash = $hash;
                $added++;
            }

            return $added;
        });
        // Anyone may read the history; the directory lets only root write.
        chmod($this->path, 0644);

        return $added;
    }

    /**
     * Checks every row: its hash and signature, and that it continues from the row before it.
     *
     * @return array{list<BootFacts>, list<string>} the rows that pass, oldest boot first, and the problems
     */
    public function verified(): array
    {
        try {
            $rows = $this->rows();
        } catch (Throwable $exception) {
            return [[], ["Could not read the boot archive in $this->path: {$exception->getMessage()}"]];
        }

        $verified = [];
        $problems = [];
        $changed = [];
        $expectedId = 1;
        $previousHash = BootChain::FIRST_PREVIOUS_HASH;
        $previousIntact = true;
        foreach ($rows as $row) {
            $id = (int) $row['id'];
            if ($id > $expectedId) {
                $problems[] = $id - 1 === $expectedId ? "Archived boot $expectedId is missing." : sprintf('Archived boots %d-%d are missing.', $expectedId, $id - 1);
            }

            $facts = BootFacts::fromArray($row);
            $intact = self::hashHolds($row, $facts) && $this->signature->verify((string) self::rowMessage($row, $facts), (string) $row['signature']);
            if (!$intact) {
                $changed[] = sprintf('%d (%s)', $id, self::when($row, $facts));
            } elseif ($id === $expectedId && $previousIntact && $row['previous_hash'] !== $previousHash) {
                $problems[] = sprintf('Archived boot %d (%s) does not continue from archived boot %d.', $id, self::when($row, $facts), $id - 1);
            } else {
                $verified[] = $facts;
            }

            $expectedId = $id + 1;
            $previousHash = (string) $row['hash'];
            $previousIntact = $intact;
        }

        if (count($changed) > self::MAX_LISTED_CHANGED) {
            $problems[] = sprintf('%d archived boots were changed after they were archived, from %s to %s.', count($changed), $changed[0], end($changed));
        } else {
            foreach ($changed as $row) {
                $problems[] = "Archived boot $row was changed after it was archived.";
            }
        }

        usort($verified, static fn (BootFacts $a, BootFacts $b): int => $a->firstEntryRealtimeUsec <=> $b->firstEntryRealtimeUsec);

        return [$verified, $problems];
    }

    /**
     * Every row, for its timestamps (BootTimestamps); none when they cannot be read, which verified() reports.
     *
     * @return list<ChainedRow>
     */
    public function chainedRows(): array
    {
        try {
            $rows = $this->rows();
        } catch (Throwable) {
            return [];
        }

        $chained = [];
        foreach ($rows as $row) {
            $facts = BootFacts::fromArray($row);
            $chained[] = new ChainedRow(
                (int) $row['id'],
                (string) $row['hash'],
                (string) $row['previous_hash'],
                (string) $row['recorded_at'],
                self::hashHolds($row, $facts),
                sprintf('Archived boot %d (%s)', (int) $row['id'], self::when($row, $facts)),
            );
        }

        return $chained;
    }

    /**
     * @return list<array<string, mixed>> every row, in order; none when there is no archive yet
     */
    private function rows(): array
    {
        if (!is_file($this->path)) {
            return [];
        }

        $database = Database::sqlite($this->path, false);
        // The root service creates it with its first archived boot.
        if ($database->select("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'boot_archive'") === []) {
            return [];
        }

        return $database->select('SELECT * FROM boot_archive ORDER BY id');
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function hashHolds(array $row, ?BootFacts $facts): bool
    {
        $message = self::rowMessage($row, $facts);

        return $message !== null && hash_equals(hash('sha256', $message), (string) $row['hash']);
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function rowMessage(array $row, ?BootFacts $facts): ?string
    {
        return $facts === null ? null : self::message((int) $row['id'], $facts, (string) $row['recorded_at'], (string) $row['previous_hash']);
    }

    /**
     * @param array<string, mixed> $row
     * @return string when the button was pressed, or the boot id where the row cannot be read
     */
    private static function when(array $row, ?BootFacts $facts): string
    {
        return $facts === null ? (string) $row['boot_id'] : BootRecord::displayTime(BootRecord::formatTime($facts->pressedAtUsec / 1e6));
    }

    /**
     * What the hash and the signature cover.
     */
    private static function message(int $id, BootFacts $facts, string $recordedAt, string $previousHash): string
    {
        return json_encode(
            ['work-log boot archive v1', $id, ...array_values($facts->toArray()), $recordedAt, $previousHash],
            JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
        );
    }
}
