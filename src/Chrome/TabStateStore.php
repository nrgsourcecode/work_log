<?php

declare(strict_types=1);

namespace WorkLog\Chrome;

/**
 * Hands the reported tab over from the bridge web server to the tracker process.
 */
final readonly class TabStateStore
{
    public function __construct(private string $path)
    {
    }

    public function save(TabState $tab): void
    {
        // Written to a temporary file and renamed, so the tracker never reads a half-written state.
        $temporaryPath = tempnam(dirname($this->path), 'work-log-');
        if ($temporaryPath === false) {
            return;
        }

        if (file_put_contents($temporaryPath, $tab->toJson()) === false || !rename($temporaryPath, $this->path)) {
            @unlink($temporaryPath);
        }
    }

    public function load(): ?TabState
    {
        $contents = is_readable($this->path) ? file_get_contents($this->path) : false;

        return $contents === false ? null : TabState::fromJson($contents);
    }
}
