<?php

declare(strict_types=1);

namespace WorkLog\SiteBlocker;

/**
 * Points the blocked domains at this computer in /etc/hosts. That only covers each domain and its
 * www. subdomain, and only for programs that use the system resolver; the browser policies cover
 * every subdomain. IP addresses cannot be blocked here.
 */
final readonly class HostsFile implements BlockEnforcer
{
    private const BLOCK_START = "\n# BLOCK MANAGED BY WORK_LOG\n# EVERYTHING BELOW THIS BLOCK WILL BE DELETED\n";
    private const BLOCK_END = "\n# END BLOCK";

    public function __construct(private string $path = '/etc/hosts')
    {
    }

    public function enforce(Blocklist $blocklist): void
    {
        $this->block($blocklist->domains);
    }

    /**
     * @param iterable<string> $domains
     */
    public function block(iterable $domains): void
    {
        $contents = file_get_contents($this->path);
        if ($contents === false) {
            return;
        }

        $block = self::BLOCK_START;
        foreach ($domains as $domain) {
            $block .= "\n127.0.0.1\t$domain";
            $block .= "\n127.0.0.1\twww.$domain";
        }
        $block .= self::BLOCK_END;

        if (str_contains($contents, $block)) {
            return;
        }

        $blockStart = strpos($contents, self::BLOCK_START);
        if ($blockStart !== false) {
            $contents = substr($contents, 0, $blockStart);
        }

        file_put_contents($this->path, $contents . $block);
    }
}
