<?php

declare(strict_types=1);

namespace WorkLog\SiteBlocker;

use Throwable;
use WorkLog\Config\SettingsFile;
use WorkLog\Logging\Logger;

/**
 * Blocks the sites below and the ones in the blockedWebsites setting. Adding a site blocks it at
 * once; anything that would unblock a site - taking it off the list, or a new version of this
 * code - only takes effect after UNBLOCK_DELAY_SECONDS of trusted time.
 */
final class SiteBlocker
{
    public const UNBLOCK_DELAY_SECONDS = 72 * 60 * 60;

    private const ALWAYS_BLOCKED = [
        'chess.com',
        'lichess.org',
        'chesspuzzle.net',
        'chesstempo.com',
        'worldchess.com',
        'wintrchess.com',
        'chesscompass.com',
        'chesspuzzler.com',
        'chesskid.com',
        'chessmood.com',
        'q3js.com',
        'dos.zone',
    ];

    /** @var array<string, true> */
    private array $reportedEntries = [];
    private ?string $lastError = null;

    /**
     * @param list<BlockEnforcer> $enforcers
     */
    public function __construct(
        private readonly SettingsFile $settingsFile,
        private readonly TrustedClock $clock,
        private readonly CoolingOff $coolingOff,
        private readonly array $enforcers,
        private readonly ?StagedUpdate $stagedUpdate,
        private readonly Logger $logger,
    ) {
    }

    /**
     * Called every few seconds by RootService.
     *
     * @return bool whether a staged version went live, so that the process has to restart
     */
    public function tick(): bool
    {
        $wanted = Blocklist::parse(
            [...self::ALWAYS_BLOCKED, ...$this->settingsFile->load()->blockedWebsites()],
            $this->reportInvalidEntry(...)
        );

        try {
            $elapsed = $this->clock->elapsed();
            $blocklist = Blocklist::parse($this->coolingOff->apply($wanted->all(), $elapsed));
        } catch (Throwable $exception) {
            // Nothing is unblocked while the time or the cooling-off cannot be kept: what waits to be unblocked stays blocked.
            $this->reportError($exception);
            $elapsed = null;
            $blocklist = Blocklist::parse([...$wanted->all(), ...$this->coolingOff->targets()]);
        }

        foreach ($this->enforcers as $enforcer) {
            try {
                $enforcer->enforce($blocklist);
            } catch (Throwable $exception) {
                $this->reportError($exception);
            }
        }

        if ($elapsed === null || $this->stagedUpdate === null) {
            return false;
        }

        try {
            return $this->stagedUpdate->promoteIfDue($elapsed);
        } catch (Throwable $exception) {
            $this->reportError($exception);
            return false;
        }
    }

    private function reportInvalidEntry(mixed $entry): void
    {
        $key = (string) json_encode($entry);
        if (isset($this->reportedEntries[$key])) {
            return;
        }

        $this->reportedEntries[$key] = true;
        $this->logger->log('blockedWebsites', "Ignoring $key: not a domain name, url or IP address", true);
    }

    private function reportError(Throwable $exception): void
    {
        $error = $exception::class . ': ' . $exception->getMessage();
        if ($error === $this->lastError) {
            return;
        }

        $this->lastError = $error;
        $this->logger->log('Error', $error, true);
    }
}
