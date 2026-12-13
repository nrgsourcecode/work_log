<?php

declare(strict_types=1);

namespace WorkLog\Screenshots;

/**
 * The screenshot settings, from the "screenshots" section of settings.json, which the limits page edits. Values
 * out of range are brought into it.
 */
final readonly class ScreenshotLimits
{
    public const MIN_INTERVAL_MINUTES = 1;
    public const MAX_INTERVAL_MINUTES = 60;
    public const MIN_KEEP_MONTHS = 1;
    public const MAX_KEEP_MONTHS = 24;
    public const MIN_GIGABYTES = 0.1;
    public const MAX_GIGABYTES = 100.0;

    /**
     * @param bool $enabled whether to take screenshots; the limits apply to the ones kept either way
     * @param int $intervalMinutes one screenshot at a random moment in each stretch of this many minutes
     * @param int $keepMonths screenshots older than this are deleted
     * @param float $maxGigabytes past this, the oldest screenshots are deleted
     */
    public function __construct(
        public bool $enabled = false,
        public int $intervalMinutes = 10,
        public int $keepMonths = 3,
        public float $maxGigabytes = 5.0,
    ) {
    }

    /**
     * @param array<string, mixed> $values
     */
    public static function fromArray(array $values): self
    {
        $defaults = new self();

        return new self(
            filter_var($values['enabled'] ?? $defaults->enabled, FILTER_VALIDATE_BOOL),
            self::clamp((int) ($values['intervalMinutes'] ?? $defaults->intervalMinutes), self::MIN_INTERVAL_MINUTES, self::MAX_INTERVAL_MINUTES),
            self::clamp((int) ($values['keepMonths'] ?? $defaults->keepMonths), self::MIN_KEEP_MONTHS, self::MAX_KEEP_MONTHS),
            round(self::clamp((float) ($values['maxGigabytes'] ?? $defaults->maxGigabytes), self::MIN_GIGABYTES, self::MAX_GIGABYTES), 1),
        );
    }

    /**
     * @return array<string, bool|int|float> as settings.json keeps it
     */
    public function toArray(): array
    {
        return [
            'enabled' => $this->enabled,
            'intervalMinutes' => $this->intervalMinutes,
            'keepMonths' => $this->keepMonths,
            'maxGigabytes' => $this->maxGigabytes,
        ];
    }

    public function maxBytes(): int
    {
        return (int) ($this->maxGigabytes * 1_000_000_000);
    }

    private static function clamp(int|float $value, int|float $min, int|float $max): int|float
    {
        return max($min, min($max, $value));
    }
}
