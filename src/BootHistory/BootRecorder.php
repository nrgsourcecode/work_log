<?php

declare(strict_types=1);

namespace WorkLog\BootHistory;

use DateTimeImmutable;
use Throwable;
use WorkLog\Logging\Logger;
use WorkLog\System\Clock;

/**
 * Records when the power button was pressed, for the first boot of each workday only: when Linux started,
 * minus how long the firmware and the boot loader ran.
 *
 * When Linux started comes from the log entry where NTP first set the clock (see JournalBoots) - the clock at
 * boot comes from the motherboard, which can be set to anything in the BIOS. Without NTP for NTP_WAIT_SECONDS,
 * it records what the unchecked clock says, marked as not confirmed, and records the boot again if NTP sets the
 * clock later in the boot.
 *
 * Once after every start, it also records the first boots of the days in the system log that have no row yet, and
 * copies what the log says about every earlier boot into the boot archive (BootArchive), which outlives the log.
 * And it has the newest rows of both timestamped by an authority outside this machine (BootTimestamper).
 */
final class BootRecorder
{
    public const NTP_WAIT_SECONDS = 600;

    // How often to look for the NTP entry, at most.
    private const RECHECK_SECONDS = 15;

    private ?string $doneBootId = null;
    private ?string $unconfirmedBootId = null;
    private float $nextCheckAt = 0.0;
    /** @var ?list<MeasuredBoot> */
    private ?array $journalBoots = null;
    private bool $importedJournal = false;
    private bool $archivedJournal = false;
    private ?string $lastError = null;

    public function __construct(
        private readonly Clock $clock,
        private readonly FirmwareTimer $firmware,
        private readonly JournalBoots $journal,
        private readonly BootRepository $repository,
        private readonly BootTableMove $tableMove,
        private readonly BootChain $chain,
        private readonly BootTimestamper $timestamper,
        private readonly FirstBootOfDay $firstBootOfDay,
        private readonly Logger $logger,
    ) {
    }

    /**
     * Never throws: the site blocker runs in the same loop.
     */
    public function tick(): void
    {
        try {
            // Until the table is in place, nothing is recorded; it is tried again on the next tick.
            $this->tableMove->run();
            $this->importJournal();
            $this->recordCurrentBoot();
        } catch (Throwable $exception) {
            $this->reportError($exception);
        }

        // Each apart from the above, so that a problem with the archive, or being offline, cannot keep a boot from being
        // recorded - nor one of them the other.
        try {
            $this->archiveJournal();
        } catch (Throwable $exception) {
            $this->reportError($exception);
        }
        try {
            $this->timestamper->tick();
        } catch (Throwable $exception) {
            $this->reportError($exception);
        }
    }

    /**
     * Once per start - once per boot - copies what the system log says about the boots before this one into the
     * boot archive, while the log still holds them.
     */
    private function archiveJournal(): void
    {
        if ($this->archivedJournal) {
            return;
        }

        // Even when it fails: the next start tries again, months before the log deletes anything it has not copied.
        $this->archivedJournal = true;
        $this->journal->archiveFinishedBoots($this->clock->bootId(), $this->clock->wallTime());
    }

    private function importJournal(): void
    {
        if ($this->importedJournal) {
            return;
        }

        if ($this->journalBoots === null) {
            // Read once per start, even when reading fails; the database may still be starting, so that part is retried.
            $this->journalBoots = [];
            $this->journalBoots = $this->journal->boots();
        }

        $recorded = $this->repository->bootIds();
        $currentBootId = $this->clock->bootId();
        foreach ($this->firstBootOfDay->selectFromJournal($this->journalBoots) as $boot) {
            // A boot recorded only before NTP set the clock is recorded again with the time NTP set.
            $done = isset($recorded[$boot->bootId]) && ($recorded[$boot->bootId] || !$boot->confirmed);
            if ($boot->bootId !== $currentBootId && !$done) {
                $this->chain->append($boot, BootRecord::SOURCE_JOURNAL, $this->clock->wallTime());
            }
        }

        $this->importedJournal = true;
    }

    private function recordCurrentBoot(): void
    {
        $bootId = $this->clock->bootId();
        $uptime = $this->clock->uptime();
        if ($this->doneBootId === $bootId || $uptime < $this->nextCheckAt) {
            return;
        }

        $this->nextCheckAt = $uptime + self::RECHECK_SECONDS;
        $linuxStartedAt = $this->journal->linuxStartedAt($bootId);
        $confirmed = $linuxStartedAt !== null;
        if (!$confirmed && ($uptime < self::NTP_WAIT_SECONDS || $this->unconfirmedBootId === $bootId)) {
            return;
        }

        // After a restart of the service, the boot may already be recorded.
        $confirmations = $this->repository->confirmations($bootId);
        if (in_array(true, $confirmations, true) || (!$confirmed && $confirmations !== [])) {
            $this->markRecorded($bootId, in_array(true, $confirmations, true));
            return;
        }

        $firmwareMs = $this->firmware->milliseconds();
        $linuxStartedAt ??= $this->clock->wallTime() - $this->clock->uptime();
        $boot = new MeasuredBoot($bootId, $linuxStartedAt - ($firmwareMs ?? 0) / 1000, $firmwareMs, $confirmed);

        if ($this->isFirstOfDay($boot)) {
            $this->chain->append($boot, BootRecord::SOURCE_LIVE, $this->clock->wallTime());
        }

        // An unconfirmed time is looked at again once NTP sets the clock: it may have been the wrong day.
        $this->markRecorded($bootId, $confirmed);
    }

    private function isFirstOfDay(MeasuredBoot $boot): bool
    {
        $pressedAt = BootRecord::formatTime($boot->pressedAt);
        if (!$this->firstBootOfDay->counts($pressedAt)) {
            return false;
        }

        $date = substr($pressedAt, 0, 10);
        $nextDate = (new DateTimeImmutable($date))->modify('+1 day')->format('Y-m-d');

        // A time NTP checked is not kept out by one it did not: that clock may have been set to anything.
        return !$this->repository->hasOtherBootBetween("$date " . FirstBootOfDay::DAY_START, "$nextDate 00:00:00", $boot->bootId, $boot->confirmed);
    }

    private function markRecorded(string $bootId, bool $confirmed): void
    {
        if ($confirmed) {
            $this->doneBootId = $bootId;
        } else {
            $this->unconfirmedBootId = $bootId;
        }
    }

    private function reportError(Throwable $exception): void
    {
        $error = $exception::class . ': ' . $exception->getMessage();
        if ($error === $this->lastError) {
            return;
        }

        $this->lastError = $error;
        $this->logger->log('Boot history error', $error, true);
    }
}
