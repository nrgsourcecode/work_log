<?php

declare(strict_types=1);

namespace WorkLog\BootHistory;

/**
 * A row of the boots table or of the boot archive, as far as its timestamps go: each row holds the hash of the row
 * before it, so a timestamp of one row covers every row before it too, as long as none of them was changed.
 */
final readonly class ChainedRow
{
    /**
     * @param string $recordedAt local time in BootRecord::TIMEZONE, as stored
     * @param bool $intact whether the hash is still that of what the row says
     * @param string $name for the problems, such as Row 12 (Mon 2026-12-07 08:47:12)
     */
    public function __construct(
        public int $id,
        public string $hash,
        public string $previousHash,
        public string $recordedAt,
        public bool $intact,
        public string $name,
    ) {
    }
}
