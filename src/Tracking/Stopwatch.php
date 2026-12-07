<?php

declare(strict_types=1);

namespace WorkLog\Tracking;

final class Stopwatch
{
    private float $startedAt;
    private float $secondsHandedOut = 0;

    public function __construct()
    {
        $this->startedAt = microtime(true);
    }

    /**
     * @return float the seconds that passed since the previous lap, or since the start for the first one
     */
    public function lap(): float
    {
        $secondsPassed = round(microtime(true) - $this->startedAt, 3);
        $lap = round($secondsPassed - $this->secondsHandedOut, 3);
        $this->secondsHandedOut += $lap;

        return $lap;
    }
}
