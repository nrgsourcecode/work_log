<?php

declare(strict_types=1);

namespace WorkLog\Tracking;

/**
 * One row of the window_details table: what was on screen and what it counts towards.
 */
final class WindowDetails
{
    private const IDLE_ACTIVITY_ID = 1;
    private const IDLE_TITLE = 'COMPUTER_IS_IDLE';

    public function __construct(
        public ?int $applicationId = null,
        public ?int $activityId = null,
        public ?int $projectId = null,
        public ?int $taskId = null,
        public ?string $windowTitle = null,
        public ?string $filePath = null,
        public ?string $windowUrl = null,
        public ?int $id = null,
    ) {
    }

    public static function idle(): self
    {
        return new self(activityId: self::IDLE_ACTIVITY_ID, windowTitle: self::IDLE_TITLE);
    }

    public function isIdle(): bool
    {
        return $this->windowTitle === self::IDLE_TITLE;
    }

    public static function fromRow(array $row): self
    {
        $integer = static fn (string $column): ?int => isset($row[$column]) ? (int) $row[$column] : null;
        $text = static fn (string $column): ?string => isset($row[$column]) ? (string) $row[$column] : null;

        return new self(
            $integer('application_id'),
            $integer('activity_id'),
            $integer('project_id'),
            $integer('task_id'),
            $text('window_title'),
            $text('file_path'),
            $text('window_url'),
            $integer('id'),
        );
    }

    /**
     * @return array<string, int|string|null> the values by column name, without the id
     */
    public function toRow(): array
    {
        return [
            'application_id' => $this->applicationId,
            'activity_id' => $this->activityId,
            'project_id' => $this->projectId,
            'task_id' => $this->taskId,
        ] + $this->description();
    }

    /**
     * @return array<string, ?string> the columns that say what was on screen
     */
    public function description(): array
    {
        return [
            'window_title' => $this->windowTitle,
            'file_path' => $this->filePath,
            'window_url' => $this->windowUrl,
        ];
    }

    public function fillBlanksFrom(self $other): void
    {
        foreach (get_object_vars($other) as $property => $value) {
            if (empty($this->$property) && !empty($value)) {
                $this->$property = $value;
            }
        }
    }
}
