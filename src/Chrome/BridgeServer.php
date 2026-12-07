<?php

declare(strict_types=1);

namespace WorkLog\Chrome;

use WorkLog\System\CommandRunner;

/**
 * The local web server the Chrome extension posts to. It serves the public folder only.
 */
final readonly class BridgeServer
{
    private const HOST = '127.0.0.1';

    public function __construct(
        private CommandRunner $shell,
        private string $extensionConfigPath,
        private string $documentRoot,
    ) {
    }

    public function start(): void
    {
        $command = sprintf(
            '%s -S %s:%d -t %s > /dev/null 2>&1 &',
            escapeshellarg(PHP_BINARY ?: 'php'),
            self::HOST,
            $this->port(),
            escapeshellarg($this->documentRoot)
        );

        $this->shell->run($command);
    }

    private function port(): int
    {
        $config = json_decode((string) file_get_contents($this->extensionConfigPath), true);

        return (int) $config['server']['port'];
    }
}
