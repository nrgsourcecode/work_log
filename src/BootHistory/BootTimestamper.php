<?php

declare(strict_types=1);

namespace WorkLog\BootHistory;

use RuntimeException;
use WorkLog\System\Clock;

/**
 * In the root service: gets a timestamp for the newest row of the boots table and of the boot archive, once each,
 * which covers every row before it too (see BootTimestamps). Offline, it tries again every few minutes.
 */
final class BootTimestamper
{
    // How often to look for a new row: a boot is recorded a minute or more after the clock was set, so this is soon enough.
    private const CHECK_SECONDS = 60;

    // How long to wait after no authority could be reached.
    private const RETRY_SECONDS = 300;

    private float $nextCheckAt = 0.0;

    /**
     * @param list<TimestampAuthority> $authorities asked in this order, until one grants a timestamp
     */
    public function __construct(
        private readonly BootTimestamps $timestamps,
        private readonly array $authorities,
        private readonly TimestampVerifier $verifier,
        private readonly Clock $clock,
    ) {
    }

    /**
     * @throws RuntimeException when no authority granted a timestamp that holds
     */
    public function tick(): void
    {
        $uptime = $this->clock->uptime();
        if ($uptime < $this->nextCheckAt) {
            return;
        }

        // Until it works.
        $this->nextCheckAt = $uptime + self::RETRY_SECONDS;
        foreach ($this->timestamps->unstamped() as [$table, $rowId, $hash]) {
            [$authority, $token] = $this->stamp($hash);
            $this->timestamps->add($table, $rowId, $authority, $token);
        }
        $this->nextCheckAt = $uptime + self::CHECK_SECONDS;
    }

    /**
     * @return array{string, TimestampToken} who granted it, and the timestamp
     */
    private function stamp(string $hash): array
    {
        $errors = [];
        foreach ($this->authorities as $authority) {
            try {
                $token = $authority->stamp($hash);
            } catch (RuntimeException $exception) {
                $errors[] = $exception->getMessage();
                continue;
            }

            // Plain HTTP: anyone on the way could have answered.
            if ($this->verifier->verify([[$token, $hash]]) === [true]) {
                return [$authority->name, $token];
            }
            $errors[] = "$authority->name: the timestamp is not signed by a timestamp authority this code trusts";
        }

        throw new RuntimeException('Could not get a timestamp: ' . implode('; ', $errors));
    }
}
