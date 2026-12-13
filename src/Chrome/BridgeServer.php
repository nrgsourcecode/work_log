<?php

declare(strict_types=1);

namespace WorkLog\Chrome;

use WorkLog\System\CommandRunner;

/**
 * The local web server the Chrome extension posts to, which also serves the screenshots page. It serves the public
 * folder only.
 */
final readonly class BridgeServer
{
    private const HOST = '127.0.0.1';

    public function __construct(
        private CommandRunner $shell,
        private int $port,
        private string $documentRoot,
    ) {
    }

    /**
     * Starts it in the background. It keeps running once this process ends, unless it is stopped.
     *
     * @return ?int its process id
     */
    public function start(): ?int
    {
        $command = sprintf(
            '%s -S %s:%d -t %s > /dev/null 2>&1 & echo $!',
            escapeshellarg(PHP_BINARY ?: 'php'),
            self::HOST,
            $this->port,
            escapeshellarg($this->documentRoot)
        );

        $processId = trim($this->shell->run($command)->lastLine());

        return ctype_digit($processId) ? (int) $processId : null;
    }

    public function address(): string
    {
        return sprintf('http://%s:%d', self::HOST, $this->port);
    }
}
