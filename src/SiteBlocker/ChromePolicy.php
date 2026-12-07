<?php

declare(strict_types=1);

namespace WorkLog\SiteBlocker;

use JsonException;
use WorkLog\System\AtomicFile;

/**
 * A managed Chrome policy. It blocks every domain on the list with all its subdomains, also in
 * incognito windows and behind a proxy or a VPN extension, and Chrome offers no way to change it.
 * Chrome notices a changed policy file by itself.
 */
final readonly class ChromePolicy implements BlockEnforcer
{
    public function __construct(private string $path = '/etc/opt/chrome/policies/managed/work-log.json')
    {
    }

    /**
     * @throws JsonException
     */
    public function enforce(Blocklist $blocklist): void
    {
        $policy = ['URLBlocklist' => array_map(Blocklist::urlHost(...), $blocklist->all())];
        $contents = json_encode($policy, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";

        if (is_file($this->path) && file_get_contents($this->path) === $contents) {
            return;
        }

        AtomicFile::write($this->path, $contents);
    }
}
