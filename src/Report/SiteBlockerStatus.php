<?php

declare(strict_types=1);

namespace WorkLog\Report;

use WorkLog\System\JsonFile;

/**
 * What the site blocker blocks, and when the sites taken off the list and a staged version take
 * effect - read from its state files, which anyone can read.
 */
final readonly class SiteBlockerStatus
{
    public function __construct(private string $stateDirectory, private float $delaySeconds)
    {
    }

    public function render(): string
    {
        $clock = (new JsonFile("$this->stateDirectory/clock.json"))->read();
        if (!isset($clock['elapsed'])) {
            return "The site blocker has not run yet: there is nothing in $this->stateDirectory.\n";
        }

        $elapsed = (float) $clock['elapsed'];
        $blocked = [];
        $leaving = [];

        $entries = (new JsonFile("$this->stateDirectory/blocked.json"))->read()['entries'] ?? [];
        foreach (is_array($entries) ? $entries : [] as $target => $entry) {
            $removedAt = is_array($entry) ? ($entry['removedAt'] ?? null) : null;
            if (is_numeric($removedAt)) {
                $leaving[(string) $target] = $this->remaining($elapsed, (float) $removedAt);
            } else {
                $blocked[] = (string) $target;
            }
        }

        $lines = ['Blocked: ' . ($blocked === [] ? 'nothing' : implode(', ', $blocked))];

        asort($leaving);
        foreach ($leaving as $target => $remaining) {
            $lines[] = "Taken off the list, still blocked for $remaining: $target";
        }

        $update = (new JsonFile("$this->stateDirectory/update.json"))->read();
        if (is_numeric($update['stagedAt'] ?? null)) {
            $lines[] = 'A staged version of the site blocker goes live in ' . $this->remaining($elapsed, (float) $update['stagedAt']);
        }

        $lines[] = '';
        $lines[] = 'The waiting time only counts what the site blocker can trust: time the computer was off counts once NTP has synchronized the clock.';

        return implode("\n", $lines) . "\n";
    }

    private function remaining(float $elapsed, float $since): string
    {
        $minutes = max(0, (int) ceil(($this->delaySeconds - ($elapsed - $since)) / 60));

        return sprintf('%d h %02d min', intdiv($minutes, 60), $minutes % 60);
    }
}
