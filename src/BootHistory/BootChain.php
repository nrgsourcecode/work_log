<?php

declare(strict_types=1);

namespace WorkLog\BootHistory;

use WorkLog\System\JsonFile;

/**
 * Appends boot records: numbered, each one holding the hash of the one before it, and signed. The
 * number and hash of the last row are also kept in a file only root can write, so deleting rows - even
 * the newest ones - shows.
 */
final readonly class BootChain
{
    public const FIRST_PREVIOUS_HASH = '0000000000000000000000000000000000000000000000000000000000000000';

    public function __construct(private BootRepository $repository, private BootSignature $signature, private JsonFile $state)
    {
    }

    /**
     * @param float $now seconds since the epoch
     */
    public function append(MeasuredBoot $boot, string $source, float $now): BootRecord
    {
        [$lastId, $lastHash] = $this->last();

        $record = new BootRecord(
            $lastId + 1,
            $boot->bootId,
            BootRecord::formatTime($boot->pressedAt),
            $boot->firmwareMs,
            $boot->confirmed,
            $source,
            BootRecord::formatTime($now),
            $lastHash,
        );
        $message = $record->message();
        $record = $record->signed(hash('sha256', $message), $this->signature->sign($message));

        $this->repository->insert($record);
        $this->state->write(['id' => $record->id, 'hash' => $record->hash]);

        return $record;
    }

    /**
     * @return array{int, string} the number and hash of the last row
     */
    private function last(): array
    {
        $state = $this->state->read();
        $last = $this->repository->last();

        // Rows deleted from the end leave a gap after the table's last row, which the audit reports. A table
        // ahead of the file means the file could not be written after the last row went in: carrying on from
        // the file would reuse that row's number for good.
        if (isset($state['id'], $state['hash']) && ($last === null || $last->id <= (int) $state['id'])) {
            return [(int) $state['id'], (string) $state['hash']];
        }

        return $last === null ? [0, self::FIRST_PREVIOUS_HASH] : [$last->id, $last->hash];
    }
}
