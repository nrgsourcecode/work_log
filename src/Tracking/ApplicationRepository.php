<?php

declare(strict_types=1);

namespace WorkLog\Tracking;

use WorkLog\Database\Database;

final readonly class ApplicationRepository
{
    public function __construct(private Database $database)
    {
    }

    public function idForPath(string $path): int
    {
        $rows = $this->database->select('SELECT `id` FROM applications WHERE `path` = ?', [$path]);
        if (!empty($rows[0]['id'])) {
            return (int) $rows[0]['id'];
        }

        return $this->database->insert('INSERT INTO applications (`path`) VALUES (?)', [$path]);
    }
}
