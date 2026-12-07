<?php

declare(strict_types=1);

namespace WorkLog\Database;

use Closure;
use PDO;
use PDOException;
use PDOStatement;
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

    public static function mysql(SettingsFile $settingsFile): self
    {
        return new self(static function () use ($settingsFile): PDO {
            $settings = $settingsFile->load()->database();

            $dsn = sprintf('mysql:host=%s;dbname=%s', $settings['host'] ?? 'localhost', $settings['database'] ?? '');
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
            $this->connection ??= ($this->connect)();
            $statement = $this->connection->prepare($sql);
            $statement->execute($parameters);

            return $statement;
        } catch (PDOException $exception) {
            $this->connection = null;
            throw new DatabaseException($exception->getMessage(), 0, $exception);
        }
    }
}
