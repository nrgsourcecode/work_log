<?php

declare(strict_types=1);

namespace WorkLog\Tracking;

use WorkLog\Database\Database;
use WorkLog\Database\DatabaseException;

final readonly class WindowDetailRepository
{
    public function __construct(private Database $database)
    {
    }

    /**
     * Finds the stored row with the same description. Only the parts of the description that
     * are known are compared; what the row counts towards is not compared at all.
     */
    public function findMatching(WindowDetails $details): ?WindowDetails
    {
        $description = array_filter($details->description(), static fn (?string $value): bool => $value !== null);
        if ($description === []) {
            throw new DatabaseException('Cannot look up window details without a title, a file path or a url');
        }

        $conditions = array_map(static fn (string $column): string => "$column = ?", array_keys($description));
        $rows = $this->database->select(
            'SELECT * FROM window_details WHERE ' . implode(' AND ', $conditions) . ' ORDER BY id LIMIT 1',
            array_values($description)
        );

        return isset($rows[0]) ? WindowDetails::fromRow($rows[0]) : null;
    }

    public function insert(WindowDetails $details): int
    {
        $row = array_filter($details->toRow(), static fn (int|string|null $value): bool => $value !== null);

        return $this->database->insert(
            'INSERT INTO window_details (' . implode(', ', array_keys($row)) . ') VALUES (' . implode(', ', array_fill(0, count($row), '?')) . ')',
            array_values($row)
        );
    }
}
