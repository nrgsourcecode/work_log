<?php

declare(strict_types=1);

namespace WorkLog\Chrome;

/**
 * Receives the focused tab from the Chrome extension.
 */
final readonly class BridgeRequestHandler
{
    public function __construct(private TabStateStore $tabs)
    {
    }

    /**
     * @return int the HTTP status code to respond with
     */
    public function handle(string $method, string $remoteAddress, string $body): int
    {
        if ($method !== 'POST') {
            return 405;
        }

        if ($remoteAddress !== '127.0.0.1') {
            return 403;
        }

        $tab = TabState::fromJson($body);
        if ($tab === null) {
            return 400;
        }

        $this->tabs->save($tab);

        return 204;
    }
}
