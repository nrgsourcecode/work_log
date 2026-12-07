<?php

declare(strict_types=1);

namespace WorkLog\SiteBlocker;

use WorkLog\System\JsonFile;

/**
 * Unblocking waits. A site that is added is blocked at once; a site that leaves the list stays
 * blocked until the delay has passed, and putting it back on the list cancels the removal.
 *
 * The entries are also kept in memory and merged with the file, keeping whichever of the two
 * blocks longer: deleting or editing the file while the service runs changes nothing, and the file
 * is written again.
 */
final class CoolingOff
{
    /** @var array<string, array{removedAt: ?float}> */
    private array $remembered = [];

    public function __construct(private readonly JsonFile $file, private readonly float $delaySeconds)
    {
    }

    /**
     * @param list<string> $wanted what the list says should be blocked
     * @param float $elapsed trusted seconds, from TrustedClock
     * @return list<string> what has to be blocked now: everything wanted, and what left the list less than the delay ago
     */
    public function apply(array $wanted, float $elapsed): array
    {
        $stored = $this->storedEntries();
        $entries = self::merge($stored, $this->remembered);

        foreach ($wanted as $target) {
            $entries[$target] = ['removedAt' => null];
        }

        foreach ($entries as $target => $entry) {
            if (in_array($target, $wanted, true)) {
                continue;
            }

            $removedAt = $entry['removedAt'];
            if ($removedAt === null) {
                $entries[$target] = ['removedAt' => $elapsed];
            } elseif ($elapsed - $removedAt >= $this->delaySeconds) {
                unset($entries[$target]);
            }
        }

        // Remembered before writing: if writing fails, what is blocked still comes from here.
        $this->remembered = $entries;
        if ($entries !== $stored) {
            $this->file->write(['entries' => $entries]);
        }

        return array_map('strval', array_keys($entries));
    }

    /**
     * Never throws: for when apply() cannot run.
     *
     * @return list<string> everything blocked or still waiting to be unblocked, as last known
     */
    public function targets(): array
    {
        return array_map('strval', array_keys(self::merge($this->storedEntries(), $this->remembered)));
    }

    /**
     * @return array<string, array{removedAt: ?float}>
     */
    private function storedEntries(): array
    {
        $stored = $this->file->read()['entries'] ?? [];
        $entries = [];

        foreach (is_array($stored) ? $stored : [] as $target => $entry) {
            $removedAt = is_array($entry) ? ($entry['removedAt'] ?? null) : null;
            $entries[(string) $target] = ['removedAt' => is_numeric($removedAt) ? (float) $removedAt : null];
        }

        return $entries;
    }

    /**
     * @param array<string, array{removedAt: ?float}> $stored
     * @param array<string, array{removedAt: ?float}> $remembered
     * @return array<string, array{removedAt: ?float}> every target in either, with the removal that ends later; not removed at all ends last
     */
    private static function merge(array $stored, array $remembered): array
    {
        $entries = $stored;
        foreach ($remembered as $target => $entry) {
            if (!isset($entries[$target]) || ($entry['removedAt'] ?? INF) > ($entries[$target]['removedAt'] ?? INF)) {
                $entries[$target] = $entry;
            }
        }

        return $entries;
    }
}
