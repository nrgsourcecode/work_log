<?php

declare(strict_types=1);

namespace WorkLog\BootHistory;

use RuntimeException;
use Throwable;
use WorkLog\Database\Database;

/**
 * Timestamps of the boots table and of the boot archive, from timestamp authorities outside this machine (RFC 3161),
 * kept in the boot history's SQLite file. The signature on a row shows only that whoever had the secret key made it,
 * whenever that was; a timestamp shows that the row was already there at the authority's time, which no one here can
 * set. A row changed and signed again by someone who read the key with sudo no longer matches its timestamp, and a
 * new timestamp for it shows when it was made.
 *
 * The root service timestamps the newest row of each table (BootTimestamper): each row holds the hash of the row
 * before it, so that timestamp covers every earlier row too. Rows recorded while the machine is offline are covered
 * once it is back online, by a later timestamp.
 */
final readonly class BootTimestamps
{
    public const BOOTS = 'boots';
    public const ARCHIVE = 'boot_archive';

    // A row with no timestamp for longer than this, by the time it was recorded, is a problem: until it has one, only
    // this machine vouches for when it was recorded.
    public const MAX_UNSTAMPED_SECONDS = 86400;

    private const SCHEMA = <<<'SQL'
        CREATE TABLE IF NOT EXISTS boot_timestamps (
            -- The row timestamped: the table it is in, and its id there
            table_name TEXT NOT NULL,
            row_id INTEGER NOT NULL,
            -- Who timestamped it, and their time from the token, local in BootRecord::TIMEZONE. Only for reading: the
            -- checks take the time from the token.
            authority TEXT NOT NULL,
            stamped_at TEXT NOT NULL,
            -- The authority's reply (RFC 3161 TimeStampResp, DER), base64: its signature covers the row's hash and the time
            token TEXT NOT NULL,
            PRIMARY KEY (table_name, row_id)
        )
        SQL;

    /**
     * @param string $path the boot history's SQLite file
     */
    public function __construct(private string $path, private TimestampVerifier $verifier)
    {
    }

    /**
     * @return list<array{string, int, string}> the newest row of each table, when it has no timestamp yet: the table,
     *     the row's id and its hash
     */
    public function unstamped(): array
    {
        if (!is_file($this->path)) {
            return [];
        }

        $database = Database::sqlite($this->path, false);
        $tables = array_column($database->select("SELECT name FROM sqlite_master WHERE type = 'table'"), 'name');
        $unstamped = [];
        foreach ([self::BOOTS, self::ARCHIVE] as $table) {
            $newest = in_array($table, $tables, true) ? ($database->select("SELECT id, hash FROM $table ORDER BY id DESC LIMIT 1")[0] ?? null) : null;
            if ($newest === null) {
                continue;
            }
            $stamped = in_array('boot_timestamps', $tables, true)
                && $database->select('SELECT 1 FROM boot_timestamps WHERE table_name = ? AND row_id = ?', [$table, (int) $newest['id']]) !== [];
            if (!$stamped) {
                $unstamped[] = [$table, (int) $newest['id'], (string) $newest['hash']];
            }
        }

        return $unstamped;
    }

    /**
     * Only root can: the file and its directory are root's.
     */
    public function add(string $table, int $rowId, string $authority, TimestampToken $token): void
    {
        Database::sqlite($this->path, true)->transaction(static function (Database $database) use ($table, $rowId, $authority, $token): void {
            $database->execute(self::SCHEMA);
            $database->execute(
                'INSERT INTO boot_timestamps (table_name, row_id, authority, stamped_at, token) VALUES (?, ?, ?, ?, ?)',
                [$table, $rowId, $authority, BootRecord::formatTime($token->time), base64_encode($token->der)]
            );
        });
        // Anyone may read the history; the directory lets only root write.
        chmod($this->path, 0644);
    }

    /**
     * Which timestamp covers each row: the earliest of the row's own and those of the rows after it, as far as each
     * holds the hash of the one before.
     *
     * @param string $table self::BOOTS or self::ARCHIVE
     * @param string $noun what the problems call more than one row: Rows, or Archived boots
     * @param list<ChainedRow> $rows every row of the table, in order
     * @param bool $checkSignatures also check each timestamp's signature (TimestampVerifier), which takes a few
     *     milliseconds each; without it, only that it is of the row's hash
     * @param ?float $unstampedBefore when given, rows recorded before then, in seconds since the epoch, that no
     *     timestamp covers are a problem
     * @return array{array<int, array{authority: string, token: TimestampToken}>, list<string>} by row id, the
     *     timestamp that covers it; and the problems
     */
    public function check(string $table, string $noun, array $rows, bool $checkSignatures, ?float $unstampedBefore): array
    {
        try {
            $stored = $this->stored($table);
        } catch (Throwable $exception) {
            return [[], ["Could not read the timestamps in $this->path: {$exception->getMessage()}"]];
        }
        // The service has not timestamped anything yet: it is an older version, or has not been online since.
        if ($stored === null) {
            return [[], []];
        }

        $rowsById = [];
        foreach ($rows as $row) {
            $rowsById[$row->id] = $row;
        }

        $problems = [];
        $valid = [];
        foreach ($stored as $rowId => [$authority, $token]) {
            // A timestamp of a row that is gone: the row's absence is what the other checks report.
            $row = $rowsById[$rowId] ?? null;
            if ($row === null) {
                continue;
            }
            if ($token === null) {
                $problems[] = "$row->name has a timestamp that cannot be read.";
            } elseif (!hash_equals($token->hash, $row->hash)) {
                $problems[] = sprintf('%s was changed after %s timestamped it, on %s.', $row->name, $authority, BootRecord::displayTime(BootRecord::formatTime($token->time)));
            } else {
                $valid[$rowId] = ['authority' => $authority, 'token' => $token];
            }
        }

        if ($checkSignatures) {
            $checks = array_map(static fn (array $timestamp): array => [$timestamp['token'], $timestamp['token']->hash], array_values($valid));
            foreach (array_combine(array_keys($valid), $this->verifier->verify($checks)) as $rowId => $holds) {
                if (!$holds) {
                    $problems[] = sprintf('The timestamp of %s, said to be from %s, is not signed by a timestamp authority this code trusts.', lcfirst($rowsById[$rowId]->name), $valid[$rowId]['authority']);
                    unset($valid[$rowId]);
                }
            }
        }

        $covered = self::cover($rows, $valid);
        if ($unstampedBefore !== null) {
            $problems = [...$problems, ...self::unstampedProblems($noun, $rows, $covered, $unstampedBefore)];
        }

        return [$covered, $problems];
    }

    /**
     * @param list<ChainedRow> $rows
     * @param array<int, array{authority: string, token: TimestampToken}> $valid
     * @return array<int, array{authority: string, token: TimestampToken}>
     */
    private static function cover(array $rows, array $valid): array
    {
        $covered = [];
        $earliest = null;
        $after = null;
        foreach (array_reverse($rows) as $row) {
            // A changed row's hash no longer vouches for the hash it holds of the row before it.
            if ($after === null || !$after->intact || $after->id !== $row->id + 1 || $after->previousHash !== $row->hash) {
                $earliest = null;
            }
            $own = $valid[$row->id] ?? null;
            if ($own !== null && ($earliest === null || $own['token']->time < $earliest['token']->time)) {
                $earliest = $own;
            }
            if ($earliest !== null && $row->intact) {
                $covered[$row->id] = $earliest;
            }
            $after = $row;
        }

        return $covered;
    }

    /**
     * @param list<ChainedRow> $rows
     * @param array<int, mixed> $covered
     * @return list<string>
     */
    private static function unstampedProblems(string $noun, array $rows, array $covered, float $unstampedBefore): array
    {
        // The rows after the last one a timestamp covers.
        $unstamped = [];
        foreach (array_reverse($rows) as $row) {
            if (isset($covered[$row->id])) {
                break;
            }
            array_unshift($unstamped, $row);
        }

        if ($unstamped === [] || BootRecord::timestamp($unstamped[0]->recordedAt) >= $unstampedBefore) {
            return [];
        }

        $first = $unstamped[0];
        $last = end($unstamped);

        return [sprintf(
            '%s %s no timestamp, though %s recorded on %s: the site blocker service could not reach a timestamp authority (see /var/lib/work-log/site-blocker.log). Until %s one, only this machine vouches for when %s recorded.',
            $first === $last ? $first->name : sprintf('%s %d-%d', $noun, $first->id, $last->id),
            $first === $last ? 'has' : 'have',
            $first === $last ? 'it was' : 'the first was',
            BootRecord::displayTime($first->recordedAt),
            $first === $last ? 'it has' : 'they have',
            $first === $last ? 'it was' : 'they were',
        )];
    }

    /**
     * @return ?array<int, array{string, ?TimestampToken}> by row id, the authority and the token, null where it cannot
     *     be read; null when nothing was timestamped yet
     */
    private function stored(string $table): ?array
    {
        if (!is_file($this->path)) {
            return null;
        }

        $database = Database::sqlite($this->path, false);
        if ($database->select("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'boot_timestamps'") === []) {
            return null;
        }

        $stored = [];
        foreach ($database->select('SELECT row_id, authority, token FROM boot_timestamps WHERE table_name = ? ORDER BY row_id', [$table]) as $row) {
            $der = base64_decode((string) $row['token'], true);
            try {
                $token = $der === false ? null : TimestampToken::fromReply($der);
            } catch (RuntimeException) {
                $token = null;
            }
            $stored[(int) $row['row_id']] = [(string) $row['authority'], $token];
        }

        return $stored;
    }
}
