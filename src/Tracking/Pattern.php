<?php

declare(strict_types=1);

namespace WorkLog\Tracking;

/**
 * One row of the patterns table: windows that match it count towards its activity, project and task.
 */
final readonly class Pattern
{
    public function __construct(
        public ?string $applicationPath = null,
        public ?int $activityId = null,
        public ?int $projectId = null,
        public ?int $taskId = null,
        public ?string $windowTitle = null,
        public ?string $filePath = null,
        public ?string $windowUrl = null,
        public bool $overrideMatchedDetails = false,
    ) {
    }

    public static function fromRow(array $row): self
    {
        $integer = static fn (string $column): ?int => isset($row[$column]) ? (int) $row[$column] : null;
        $text = static fn (string $column): ?string => isset($row[$column]) ? (string) $row[$column] : null;

        return new self(
            $text('application_path'),
            $integer('activity_id'),
            $integer('project_id'),
            $integer('task_id'),
            $text('window_title'),
            $text('file_path'),
            $text('window_url'),
            (bool) ($row['override_matched_details'] ?? false),
        );
    }

    public function matchesApplication(string $applicationPath): bool
    {
        return Wildcard::matches($applicationPath, $this->applicationPath);
    }

    public function matches(WindowDetails $window): bool
    {
        return Wildcard::matches($window->windowTitle, $this->windowTitle)
            && Wildcard::matches($window->filePath, $this->filePath)
            && Wildcard::matches($window->windowUrl, $this->windowUrl);
    }

    /**
     * Fills in what the window does not say yet. An overriding pattern replaces the description
     * as well, so that everything it matches is logged as one and the same row.
     */
    public function applyTo(WindowDetails $window): void
    {
        $override = $this->overrideMatchedDetails;

        if ($override || $window->activityId === null) {
            $window->activityId = $this->activityId;
        }
        if ($override || $window->projectId === null) {
            $window->projectId = $this->projectId;
        }
        if ($override || $window->taskId === null) {
            $window->taskId = $this->taskId;
        }
        if ($override || $window->windowTitle === null) {
            $window->windowTitle = $this->windowTitle;
        }
        if ($override || $window->filePath === null) {
            $window->filePath = $this->filePath;
        }
        if ($override || $window->windowUrl === null) {
            $window->windowUrl = $this->windowUrl;
        }
    }
}
