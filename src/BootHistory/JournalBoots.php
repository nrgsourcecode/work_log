<?php

declare(strict_types=1);

namespace WorkLog\BootHistory;

use RuntimeException;
use WorkLog\System\CommandRunner;

/**
 * Boot times from the system log, read by tools/boot-analyzer, and from the boot archive for the boots the log has
 * deleted since.
 *
 * The analyzer works the times out as follows (see tools/boot-analyzer/src/boots.rs):
 * - When Linux started: from the entry where NTP first set the clock, which timesyncd writes with the time it set
 *   and the uptime at that moment. Without one, the "Startup finished" entry gives what the unchecked clock said,
 *   and without that, the first entry the log holds for the boot - unless that is not from the start of the boot.
 * - How long the firmware and the boot loader ran: from the "Startup finished" entry.
 *
 * Any program can write a log entry with any MESSAGE_ID and fields, so only entries from the timesyncd service
 * and from systemd itself (PID 1) are believed: the log adds _SYSTEMD_UNIT and _PID itself, and no program can fake them.
 */
final readonly class JournalBoots
{
    /**
     * @param string $analyzer the boot-analyzer program
     */
    public function __construct(private CommandRunner $shell, private string $analyzer, private BootArchive $archive)
    {
    }

    /**
     * What the system log itself says, without the archive.
     *
     * @param list<string> $bootIds the boots to read; none for every boot the log holds
     * @return list<BootFacts> oldest first; a boot the log does not hold is left out
     */
    public function facts(array $bootIds = []): array
    {
        $command = implode(' ', array_map(escapeshellarg(...), [$this->analyzer, ...$bootIds])) . ' 2>/dev/null';
        $result = $this->shell->run($command);
        $rows = json_decode($result->output(), true);
        if (!$result->succeeded() || !is_array($rows)) {
            throw new RuntimeException('Could not read the boots in the system log');
        }

        $facts = [];
        foreach ($rows as $row) {
            $boot = is_array($row) ? BootFacts::fromArray($row) : null;
            if ($boot === null) {
                throw new RuntimeException('The boot analyzer gave a boot this does not understand: ' . json_encode($row));
            }
            $facts[] = $boot;
        }

        return $facts;
    }

    /**
     * @return list<MeasuredBoot> every boot the system log holds, and before the first of them the archived boots it
     *     no longer holds; oldest first
     */
    public function boots(): array
    {
        return self::combine($this->facts(), $this->archive->verified()[0]);
    }

    /**
     * The log first. The archive only for what the log has lost: the boots from before its first entry, and the
     * start of the oldest boot it still holds part of, if the archive has that boot from before the log lost it.
     *
     * @param list<BootFacts> $live what the system log says, oldest first
     * @param list<BootFacts> $archived what the archive says
     * @return list<MeasuredBoot> oldest first
     */
    public static function combine(array $live, array $archived): array
    {
        $liveIds = [];
        $logStartsAt = PHP_INT_MAX;
        foreach ($live as $facts) {
            $liveIds[$facts->bootId] = true;
            $logStartsAt = min($logStartsAt, $facts->firstEntryRealtimeUsec);
        }

        $boots = [];
        $archivedById = [];
        foreach ($archived as $facts) {
            $archivedById[$facts->bootId] = $facts;
            if (!isset($liveIds[$facts->bootId]) && $facts->firstEntryRealtimeUsec < $logStartsAt) {
                $boots[] = $facts->measured(true);
            }
        }

        foreach ($live as $facts) {
            $kept = $archivedById[$facts->bootId] ?? null;
            $boots[] = $facts->startLost && $kept !== null && !$kept->startLost ? $kept->measured(true) : $facts->measured();
        }

        return $boots;
    }

    /**
     * @return ?float when Linux started in the given boot, worked out from the entry where NTP first set the
     *     clock; null while there is none, or when the log cannot be read
     */
    public function linuxStartedAt(string $bootId): ?float
    {
        try {
            $boots = $this->facts([$bootId]);
        } catch (RuntimeException) {
            return null;
        }

        foreach ($boots as $boot) {
            if ($boot->bootId === $bootId && $boot->confirmed) {
                return $boot->linuxStartedAtUsec / 1e6;
            }
        }

        return null;
    }

    /**
     * Archives every boot the log holds that the archive does not have yet, except the running one: its log is not
     * complete until it ends. Only root can: the archive is root's.
     *
     * @param float $now seconds since the epoch
     * @return int how many boots it added
     */
    public function archiveFinishedBoots(string $currentBootId, float $now): int
    {
        $finished = array_values(array_filter($this->facts(), static fn (BootFacts $boot): bool => $boot->bootId !== $currentBootId));

        return $this->archive->add($finished, $now);
    }

    /**
     * @return list<string> the archive's rows that do not pass the check
     */
    public function archiveProblems(): array
    {
        return $this->archive->verified()[1];
    }
}
