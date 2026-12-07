<?php

declare(strict_types=1);

namespace WorkLog\Config;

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

    private function list(string $key): array
    {
        $values = $this->values[$key] ?? [];

        return is_array($values) ? $values : [];
    }
}
