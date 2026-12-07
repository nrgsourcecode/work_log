<?php

declare(strict_types=1);

namespace WorkLog\Tracking;

use WorkLog\Database\Database;

final readonly class PatternRepository
{
    public function __construct(private Database $database)
    {
    }

    /**
     * @return list<Pattern> in the order they have to be tried
     */
    public function forApplication(string $applicationPath): array
    {
        $patterns = [];
        foreach ($this->database->select('SELECT * FROM patterns ORDER BY sort_order, id') as $row) {
            $pattern = Pattern::fromRow($row);
            if ($pattern->matchesApplication($applicationPath)) {
                $patterns[] = $pattern;
            }
        }

        return $patterns;
    }
}
