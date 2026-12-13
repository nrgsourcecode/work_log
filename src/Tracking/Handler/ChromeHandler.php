<?php

declare(strict_types=1);

namespace WorkLog\Tracking\Handler;

use WorkLog\Chrome\ExtensionWatch;
use WorkLog\Chrome\TabStateStore;
use WorkLog\Tracking\WindowDetails;
use WorkLog\Tracking\WindowTitle;

final readonly class ChromeHandler implements WindowHandler
{
    // An incognito window: neither its url nor its title is known.
    public const PRIVATE_TITLE = 'PRIVATE_BROWSING';
    private const MAX_URL_LENGTH = 512;

    // Chrome shows "<tab title> - Google Chrome" as the window title. The extension reports the
    // tab title only; the suffix is added so that titles keep the form that the rows and the
    // patterns in the database already have.
    private const WINDOW_TITLE_SUFFIX = ' - Google Chrome';

    public function __construct(private TabStateStore $tabs, private ExtensionWatch $extension)
    {
    }

    public function supports(string $applicationPath): bool
    {
        return str_contains($applicationPath, 'chrome/chrome');
    }

    public function handle(WindowDetails $details): void
    {
        $tab = $this->tabs->load();
        $this->extension->check($tab);

        $url = trim((string) $tab?->url);

        if (!$url) {
            $details->windowTitle = self::PRIVATE_TITLE;
            return;
        }

        // The title is taken from the same report as the url, not from the focused window:
        // with several Chrome windows open those two could belong to different windows.
        if ($tab->title !== null && $tab->title !== '') {
            $details->windowTitle = WindowTitle::normalize($tab->title . self::WINDOW_TITLE_SUFFIX);
        }

        $details->windowUrl = mb_substr(explode('&', $url)[0], 0, self::MAX_URL_LENGTH);
    }
}
