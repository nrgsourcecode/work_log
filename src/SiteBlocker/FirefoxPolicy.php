<?php

declare(strict_types=1);

namespace WorkLog\SiteBlocker;

use RuntimeException;
use WorkLog\System\JsonFile;

/**
 * The same as ChromePolicy for Firefox, which keeps all its policies in one file: only the
 * WebsiteFilter policy is managed here, anything else in the file is left alone. Firefox reads its
 * policies when it starts, so a change applies after Firefox is restarted.
 */
final readonly class FirefoxPolicy implements BlockEnforcer
{
    public function __construct(private string $path = '/etc/firefox/policies/policies.json')
    {
    }

    public function enforce(Blocklist $blocklist): void
    {
        $file = new JsonFile($this->path);
        $data = $file->read();
        $policies = is_array($data['policies'] ?? null) ? $data['policies'] : [];

        // A match pattern with "*." covers the domain itself and all its subdomains.
        $patterns = array_map(
            static fn (string $target): string => '*://' . (Blocklist::isIpAddress($target) ? Blocklist::urlHost($target) : "*.$target") . '/*',
            $blocklist->all()
        );

        if ($patterns === []) {
            unset($policies['WebsiteFilter']);
        } else {
            $policies['WebsiteFilter'] = ['Block' => $patterns];
        }

        // An empty PHP array would be written as a JSON list, which neither Firefox nor jq takes for policies.
        $wanted = $data;
        unset($wanted['policies']);
        if ($policies !== []) {
            $wanted = ['policies' => $policies] + $data;
        }

        if ($wanted === $data) {
            return;
        }

        if ($wanted === []) {
            if (!unlink($this->path)) {
                throw new RuntimeException("Could not delete $this->path");
            }
            return;
        }

        $file->write($wanted);
    }
}
