<?php

declare(strict_types=1);

namespace WorkLog\BootHistory;

use Closure;
use RuntimeException;
use WorkLog\Database\Database;
use WorkLog\Database\DatabaseException;
use WorkLog\System\JsonFile;

/**
 * The boots table lives in the boot history's SQLite file, next to the boot archive, which only root can write. It
 * used to be in the work log's MySQL database, where anyone with the database password could change it: the
 * signatures showed that, but could not stop it.
 *
 * The root service creates the table, and the first time it moves the rows over from MySQL as they are: the hash and
 * the signature cover the values, not the database, so they still hold. It does that on its own first start rather
 * than at installation, because the old version goes on recording into MySQL for the 72 hours until the new one takes
 * over. The MySQL table is left as it was; it can be dropped once reboot-history.php shows the rows from here.
 */
final class BootTableMove
{
    private const SCHEMA = [
        <<<'SQL'
            CREATE TABLE IF NOT EXISTS boots (
                id INTEGER NOT NULL PRIMARY KEY,
                boot_id TEXT NOT NULL,
                -- Local time in BootRecord::TIMEZONE, to the millisecond: Y-m-d H:i:s.v
                pressed_at TEXT NOT NULL,
                -- How long the firmware and the boot loader ran before Linux started; NULL when unknown
                firmware_ms INTEGER NULL,
                -- Whether NTP had checked the clock the time was worked out from: 1 or 0
                confirmed INTEGER NOT NULL,
                -- live: recorded during the boot; journal: worked out later from the system log
                source TEXT NOT NULL,
                recorded_at TEXT NOT NULL,
                previous_hash TEXT NOT NULL,
                hash TEXT NOT NULL,
                signature TEXT NOT NULL
            )
            SQL,
        'CREATE INDEX IF NOT EXISTS boots_boot_id ON boots (boot_id)',
        'CREATE INDEX IF NOT EXISTS boots_pressed_at ON boots (pressed_at)',
    ];

    private bool $done = false;

    /**
     * @param Database $sqlite the boot history's SQLite file, writable
     * @param Closure(): Database $mysql the work log's database, connected to only when there are rows to move
     * @param JsonFile $chainState the service's copy of the last row it wrote
     */
    public function __construct(
        private readonly string $path,
        private readonly Database $sqlite,
        private readonly Closure $mysql,
        private readonly JsonFile $chainState,
    ) {
    }

    /**
     * Whether the root service has created the table in the SQLite file yet; until then, it is still in MySQL.
     */
    public static function moved(string $path): bool
    {
        if (!is_file($path)) {
            return false;
        }

        try {
            return Database::sqlite($path, false)->select("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'boots'") !== [];
        } catch (DatabaseException) {
            return false;
        }
    }

    /**
     * Creates the table, and moves the rows from MySQL into it when it is new. Nothing may be recorded until this has
     * worked: a row recorded first would take the number of a row still to come.
     *
     * @throws DatabaseException while MySQL cannot be read and there are rows to move: the caller tries again
     */
    public function run(): void
    {
        if ($this->done) {
            return;
        }

        $rows = self::moved($this->path) ? [] : $this->rowsToMove();
        $this->sqlite->transaction(static function (Database $sqlite) use ($rows): void {
            foreach (self::SCHEMA as $statement) {
                $sqlite->execute($statement);
            }

            $repository = new BootRepository($sqlite);
            // Never twice: the table may have rows that a moment ago could not be read.
            if ($rows === [] || $repository->last() !== null) {
                return;
            }
            foreach ($rows as $row) {
                $repository->insert(BootRecord::fromRow($row));
            }

            // Read back, the signatures must still hold: what they cover must be the same, value for value.
            $moved = $repository->all();
            foreach ($rows as $index => $row) {
                $before = BootRecord::fromRow($row);
                $after = $moved[$index] ?? null;
                if ($after === null || $after->message() !== $before->message() || $after->hash !== $before->hash || $after->signature !== $before->signature) {
                    throw new RuntimeException("Row $before->id of the boots table changed on its way from MySQL to SQLite; nothing was moved.");
                }
            }
        });
        // Anyone may read the history; the directory lets only root write.
        chmod($this->path, 0644);

        $this->done = true;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function rowsToMove(): array
    {
        try {
            return ($this->mysql)()->select('SELECT * FROM `boots` ORDER BY `id`');
        } catch (DatabaseException $exception) {
            // No MySQL table, or MySQL not up yet. The service's copy of the last row says whether rows were ever
            // recorded: if not, this is a new installation with nothing to move.
            if ((int) ($this->chainState->read()['id'] ?? 0) === 0) {
                return [];
            }
            throw $exception;
        }
    }
}
