<?php

declare(strict_types=1);

namespace WorkLog\Screenshots;

use Closure;
use Throwable;
use WorkLog\Config\Settings;
use WorkLog\Logging\ErrorReporter;
use WorkLog\Tracking\Handler\ChromeHandler;
use WorkLog\Tracking\WindowDetails;

/**
 * Takes one screenshot of the focused window at a random moment in every stretch of the interval (10 minutes, say),
 * the way Upwork's work diary does: a moment that cannot be told in advance cannot be prepared for. Never while
 * you are idle, the screen is locked, or in an incognito window; then it picks another moment in what is left of
 * the stretch.
 *
 * Also keeps the screenshots within the limits, once an hour and after each one, even while they are off.
 */
final class ScreenshotTaker
{
    private const PRUNE_INTERVAL_SECONDS = 3600;

    private ?int $stretch = null;
    private float $takeAt = INF;
    private bool $taken = false;
    private float $prunedAt = -INF;
    private ?string $lastError = null;

    /** @var Closure(): float */
    private Closure $random;

    /**
     * @param ?Closure(): float $random a number from 0 to 1; random_int's by default
     */
    public function __construct(
        private readonly ScreenshotCamera $camera,
        private readonly ScreenshotStore $store,
        private readonly ErrorReporter $errors,
        ?Closure $random = null,
    ) {
        $this->random = $random ?? static fn (): float => random_int(0, 1_000_000) / 1_000_000;
    }

    /**
     * Never throws: tracking goes on without screenshots.
     *
     * @param WindowDetails $window the focused window, as the tracker logged it just now
     * @param float $now seconds since the epoch
     */
    public function tick(Settings $settings, WindowDetails $window, float $now): void
    {
        $limits = $settings->screenshotLimits();
        try {
            if ($limits->enabled && $this->isTime($limits, $now)) {
                // Once per stretch, even when it fails: the next try is in the next stretch.
                $this->taken = true;
                if ($window->isIdle() || $window->windowTitle === ChromeHandler::PRIVATE_TITLE || !$this->take($window, $now, $settings->timezone())) {
                    $this->taken = false;
                    $this->takeAt = $this->momentBetween($now, $this->stretchEnd($limits));
                } else {
                    $this->lastError = null;
                    $this->prunedAt = -INF;
                }
            }

            if ($now - $this->prunedAt >= self::PRUNE_INTERVAL_SECONDS) {
                $this->prunedAt = $now;
                $this->store->prune($limits, $now, $settings->timezone());
            }
        } catch (Throwable $exception) {
            $this->report($exception->getMessage());
        }
    }

    private function isTime(ScreenshotLimits $limits, float $now): bool
    {
        $seconds = $limits->intervalMinutes * 60;
        $stretch = intdiv((int) $now, $seconds);
        if ($stretch !== $this->stretch) {
            // Started in the middle of a stretch, or the interval changed: a moment in what is left of it.
            $this->stretch = $stretch;
            $this->taken = false;
            $this->takeAt = $this->momentBetween($now, ($stretch + 1) * $seconds);
        }

        return !$this->taken && $now >= $this->takeAt;
    }

    private function stretchEnd(ScreenshotLimits $limits): float
    {
        return (float) (($this->stretch ?? 0) + 1) * $limits->intervalMinutes * 60;
    }

    private function momentBetween(float $from, float $to): float
    {
        return $from + ($this->random)() * max(0.0, $to - $from);
    }

    /**
     * @return bool false while the screen is locked or no window has the focus
     */
    private function take(WindowDetails $window, float $now, string $timezone): bool
    {
        $png = $this->camera->focusedWindow();
        if ($png === null) {
            return false;
        }

        try {
            $this->store->add($png, $window->id, $now, $timezone);
        } finally {
            @unlink($png);
        }

        return true;
    }

    /**
     * Once until it changes: a missing extension would otherwise notify every few minutes.
     */
    private function report(string $error): void
    {
        if ($error === $this->lastError) {
            return;
        }

        $this->lastError = $error;
        $this->errors->report("Screenshots: $error");
    }
}
