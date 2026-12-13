<?php

declare(strict_types=1);

namespace WorkLog\BootHistory;

use RuntimeException;

/**
 * Checks timestamps with openssl ts -verify: that the authority's signature covers the hash and the time, and that
 * its certificate leads to one of the pinned certificates, as it was at the time of the timestamp - authority
 * certificates expire years before the timestamps they made stop counting.
 *
 * Anyone can do the same without this code, given the row's hash and the token:
 * openssl ts -verify -digest HASH -in TOKEN.tsr -CAfile src/BootHistory/timestamp-authorities.pem -partial_chain -attime TIME
 */
final readonly class TimestampVerifier
{
    public const PINNED_ROOTS = __DIR__ . '/timestamp-authorities.pem';

    // openssl runs this many at once: each takes a few milliseconds, mostly starting up.
    private const PARALLEL = 8;

    public function __construct(private string $rootsPath = self::PINNED_ROOTS)
    {
    }

    /**
     * @param list<array{TimestampToken, string}> $checks each token, with the hash it must cover, hex encoded
     * @return list<bool> for each, in the same order, whether it holds
     */
    public function verify(array $checks): array
    {
        if ($checks === []) {
            return [];
        }

        $directory = sys_get_temp_dir() . '/work-log-timestamps-' . bin2hex(random_bytes(8));
        if (!mkdir($directory, 0700)) {
            throw new RuntimeException("Could not make $directory to check the timestamps in");
        }

        try {
            $results = [];
            foreach (array_chunk($checks, self::PARALLEL, true) as $chunk) {
                $processes = [];
                foreach ($chunk as $index => [$token, $hash]) {
                    $file = "$directory/$index.tsr";
                    file_put_contents($file, $token->der);
                    $processes[$index] = $this->start($file, $hash, $token->time);
                }
                foreach ($processes as $index => $process) {
                    $results[$index] = $process !== false && proc_close($process) === 0;
                    @unlink("$directory/$index.tsr");
                }
            }

            return $results;
        } finally {
            array_map(unlink(...), glob("$directory/*") ?: []);
            rmdir($directory);
        }
    }

    /**
     * @return resource|false
     */
    private function start(string $file, string $hash, float $time): mixed
    {
        // -partial_chain: a pinned certificate is enough, root or not (see the file); only those count.
        $command = ['openssl', 'ts', '-verify', '-digest', $hash, '-in', $file, '-CAfile', $this->rootsPath, '-partial_chain', '-attime', (string) (int) $time];
        $quiet = [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']];

        // Not the system's openssl.cnf: it has nothing to do with this, and an error in it should not fail the check.
        return proc_open($command, $quiet, $pipes, null, ['OPENSSL_CONF' => '/dev/null'] + getenv());
    }
}
