<?php

declare(strict_types=1);

namespace WorkLog\BootHistory;

use DateTimeImmutable;
use DateTimeZone;

/**
 * One row of the boots table. The hash and the signature cover every other column, and each row holds the
 * hash of the row before it, so a row changed, added or deleted afterwards shows.
 */
final readonly class BootRecord
{
    public const SOURCE_LIVE = 'live';
    public const SOURCE_JOURNAL = 'journal';

    /**
     * The time zone the times are stored and shown in. It is fixed here, in the root-owned code, rather than
     * taken from php.ini or the system: a PHP upgrade that resets php.ini, or setting another time zone with
     * timedatectl, would otherwise move every new row - and read every old one back as another moment.
     */
    public const TIMEZONE = 'Europe/Belgrade';

    /**
     * @param string $pressedAt local time in TIMEZONE, as stored: Y-m-d H:i:s.v
     * @param string $recordedAt local time in TIMEZONE, as stored: Y-m-d H:i:s.v
     */
    public function __construct(
        public int $id,
        public string $bootId,
        public string $pressedAt,
        public ?int $firmwareMs,
        public bool $confirmed,
        public string $source,
        public string $recordedAt,
        public string $previousHash,
        public string $hash = '',
        public string $signature = '',
    ) {
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        return new self(
            (int) $row['id'],
            (string) $row['boot_id'],
            (string) $row['pressed_at'],
            $row['firmware_ms'] === null ? null : (int) $row['firmware_ms'],
            (bool) $row['confirmed'],
            (string) $row['source'],
            (string) $row['recorded_at'],
            (string) $row['previous_hash'],
            (string) $row['hash'],
            (string) $row['signature'],
        );
    }

    /**
     * @param float $timestamp seconds since the epoch
     * @return string the local time in TIMEZONE, to the millisecond, as the table stores it - cut, never rounded up:
     *     08:59:59.9996 is still 08:59:59.999
     */
    public static function formatTime(float $timestamp): string
    {
        // To the whole microsecond first, as the system log keeps time: a float such as .512 is really .51199999...
        $milliseconds = intdiv((int) round($timestamp * 1_000_000), 1000);
        $time = DateTimeImmutable::createFromFormat('U', (string) intdiv($milliseconds, 1000))
            ->setTimezone(new DateTimeZone(self::TIMEZONE));

        return $time->format('Y-m-d H:i:s') . sprintf('.%03d', $milliseconds % 1000);
    }

    /**
     * @param string $storedTime a local time in TIMEZONE, as the table stores it
     * @return float seconds since the epoch
     */
    public static function timestamp(string $storedTime): float
    {
        $time = DateTimeImmutable::createFromFormat('Y-m-d H:i:s.v', $storedTime, new DateTimeZone(self::TIMEZONE));

        return $time === false ? 0.0 : (float) $time->format('U.u');
    }

    /**
     * @param string $storedTime a local time in TIMEZONE, as the table stores it
     * @return string with the day of the week, to the second - cut, never rounded up: 08:59:59.9 was still before 9
     */
    public static function displayTime(string $storedTime, bool $withMilliseconds = false): string
    {
        $time = (new DateTimeImmutable(substr($storedTime, 0, 19), new DateTimeZone(self::TIMEZONE)))->format('D Y-m-d H:i:s');

        return $withMilliseconds ? $time . substr($storedTime, 19, 4) : $time;
    }

    /**
     * What the hash and the signature cover.
     */
    public function message(): string
    {
        return json_encode(
            ['work-log boot v1', $this->id, $this->bootId, $this->pressedAt, $this->firmwareMs, $this->confirmed, $this->source, $this->recordedAt, $this->previousHash],
            JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
        );
    }

    public function chained(): ChainedRow
    {
        return new ChainedRow(
            $this->id,
            $this->hash,
            $this->previousHash,
            $this->recordedAt,
            hash_equals(hash('sha256', $this->message()), $this->hash),
            sprintf('Row %d (%s)', $this->id, self::displayTime($this->pressedAt)),
        );
    }

    public function signed(string $hash, string $signature): self
    {
        return new self($this->id, $this->bootId, $this->pressedAt, $this->firmwareMs, $this->confirmed, $this->source, $this->recordedAt, $this->previousHash, $hash, $signature);
    }
}
