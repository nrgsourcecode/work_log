<?php

declare(strict_types=1);

namespace WorkLog\Config;

use WorkLog\Screenshots\ScreenshotLimits;

final readonly class Settings
{
    public function __construct(private array $values)
    {
    }

    public function timezone(): string
    {
        return (string) ($this->values['timezone'] ?? 'UTC');
    }

    public function workdayStart(string $default = '00:00'): string
    {
        return (string) ($this->values['workdayStart'] ?? $default);
    }

    public function refreshInterval(): int
    {
        return max(0, (int) ($this->values['refreshInterval'] ?? 3));
    }

    public function idleTimeoutSeconds(): float
    {
        return (float) ($this->values['idleTimeoutSeconds'] ?? 120);
    }

    public function loggingEnabled(): bool
    {
        return (bool) ($this->values['enableLogging'] ?? false);
    }

    public function upworkEnabledProjectIds(): array
    {
        return $this->list('upworkEnabledProjectIds');
    }

    public function blockedWebsites(): array
    {
        return $this->list('blockedWebsites');
    }

    public function database(): array
    {
        $database = $this->values['db'] ?? [];

        return is_array($database) ? $database : [];
    }

    public function screenshotLimits(): ScreenshotLimits
    {
        $screenshots = $this->values['screenshots'] ?? [];

        return ScreenshotLimits::fromArray(is_array($screenshots) ? $screenshots : []);
    }

    /**
     * @return ?string where to keep the screenshots, when set; the limits page does not change it
     */
    public function screenshotDirectory(): ?string
    {
        $directory = $this->values['screenshots']['directory'] ?? null;

        return is_string($directory) && str_starts_with($directory, '/') ? rtrim($directory, '/') : null;
    }

    private function list(string $key): array
    {
        $values = $this->values[$key] ?? [];

        return is_array($values) ? $values : [];
    }
}
