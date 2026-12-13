<?php

declare(strict_types=1);

namespace WorkLog\Database;

use Closure;
use PDO;
use PDOException;
use PDOStatement;
use Pdo\Sqlite;
use RuntimeException;
use Throwable;
use WorkLog\Config\SettingsFile;

final class Database
{
    private ?PDO $connection = null;

    /**
     * @param Closure(): PDO $connect
     */
    public function __construct(private readonly Closure $connect)
    {
    }

    /**
     * @param bool $testOnly true to connect only to a test database - see isTestDatabase(). Checked on every
     *     connection, because the settings are read again each time.
     * @throws RuntimeException on connecting, when $testOnly and the settings name another database
     */
    public static function mysql(SettingsFile $settingsFile, bool $testOnly = false): self
    {
        return new self(static function () use ($settingsFile, $testOnly): PDO {
            $settings = $settingsFile->load()->database();
            $name = (string) ($settings['database'] ?? '');
            if ($testOnly && !self::isTestDatabase($name)) {
                throw new RuntimeException("The test mode only uses a database whose name ends in _test, and $settingsFile->path names \"$name\"");
            }

            $dsn = sprintf('mysql:host=%s;dbname=%s', $settings['host'] ?? 'localhost', $name);
            if (!empty($settings['port'])) {
                $dsn .= ';port=' . (int) $settings['port'];
            }

            return new PDO($dsn, (string) ($settings['username'] ?? ''), (string) ($settings['password'] ?? ''), [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_EMULATE_PREPARES => false,
            ]);
        });
    }

    /**
     * @param bool $writable false to open it read-only: a user can read a file only root may write
     */
    public static function sqlite(string $path, bool $writable): self
    {
        return new self(static fn (): PDO => PDO::connect('sqlite:' . $path, options: [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            // Another process may be writing; wait for it rather than fail.
            PDO::ATTR_TIMEOUT => 10,
            Sqlite::ATTR_OPEN_FLAGS => $writable ? Sqlite::OPEN_READWRITE | Sqlite::OPEN_CREATE : Sqlite::OPEN_READONLY,
        ]));
    }

    /**
     * A test database is one whose name ends in _test, such as work_log_test: the test mode uses no other.
     */
    public static function isTestDatabase(string $name): bool
    {
        return str_ends_with($name, '_test');
    }

    /**
     * Runs $work in a transaction: all of it is kept, or none of it.
     *
     * @template T
     * @param Closure(self): T $work
     * @return T
     */
    public function transaction(Closure $work): mixed
    {
        $connection = $this->connection();
        $connection->beginTransaction();
        try {
            $result = $work($this);
            $connection->commit();

            return $result;
        } catch (Throwable $exception) {
            if ($connection->inTransaction()) {
                $connection->rollBack();
            }
            throw $exception;
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function select(string $sql, array $parameters = []): array
    {
        return $this->run($sql, $parameters)->fetchAll(PDO::FETCH_ASSOC);
    }

    public function insert(string $sql, array $parameters = []): int
    {
        $this->run($sql, $parameters);

        return (int) $this->connection->lastInsertId();
    }

    public function execute(string $sql, array $parameters = []): void
    {
        $this->run($sql, $parameters);
    }

    public function disconnect(): void
    {
        $this->connection = null;
    }

    private function run(string $sql, array $parameters): PDOStatement
    {
        try {
            $statement = $this->connection()->prepare($sql);
            $statement->execute($parameters);

            return $statement;
        } catch (PDOException $exception) {
            // Not in a transaction: the transaction's own rollback needs the connection.
            if (!$this->connection?->inTransaction()) {
                $this->connection = null;
            }
            throw new DatabaseException($exception->getMessage(), 0, $exception);
        }
    }

    private function connection(): PDO
    {
        try {
            return $this->connection ??= ($this->connect)();
        } catch (PDOException $exception) {
            throw new DatabaseException($exception->getMessage(), 0, $exception);
        }
    }
}
