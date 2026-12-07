<?php

declare(strict_types=1);

namespace WorkLog\SiteBlocker;

use WorkLog\System\AtomicFile;
use WorkLog\System\CommandRunner;

/**
 * Blocks TCP connections from this computer to the IP addresses on the list, which /etc/hosts
 * cannot do - meant for the router, whose admin pages are reached by address. Port 53 stays open
 * in case the address is also the DNS server. The rules live in an nftables table of their own,
 * which is gone after a reboot until the site blocker puts it back.
 *
 * The table is left alone only while it lists exactly as it did right after it was made: any rule
 * added to it - an accept in front of the block, say - or taken out of it makes it be made again.
 */
final class Firewall implements BlockEnforcer
{
    private const NFT = '/usr/sbin/nft';
    private const TABLE = 'inet work_log';

    /** @var ?array{string, string} the ruleset last applied, and how the table listed right after */
    private ?array $applied = null;

    public function __construct(private readonly CommandRunner $shell, private readonly string $rulesPath)
    {
    }

    public function enforce(Blocklist $blocklist): void
    {
        $listing = $this->listTable();

        if ($blocklist->ipAddresses === []) {
            if ($listing !== null) {
                $this->shell->run(self::NFT . ' delete table ' . self::TABLE . ' 2>/dev/null');
            }
            $this->applied = null;
            return;
        }

        // The rule comment carries a checksum of the addresses, so that the listing shows which list it is.
        $marker = 'work-log ' . substr(hash('sha256', implode(' ', $blocklist->ipAddresses)), 0, 16);
        $ruleset = $this->ruleset($blocklist->ipAddresses, $marker);
        if ($listing !== null && $this->applied === [$ruleset, $listing]) {
            return;
        }

        $this->applied = null;
        if (AtomicFile::write($this->rulesPath, $ruleset, 0600)
            && $this->shell->run(self::NFT . ' -f ' . escapeshellarg($this->rulesPath) . ' 2>/dev/null')->succeeded()) {
            $listing = $this->listTable();
            $this->applied = $listing === null ? null : [$ruleset, $listing];
        }
    }

    /**
     * @return ?string null when there is no such table
     */
    private function listTable(): ?string
    {
        $listing = $this->shell->run(self::NFT . ' list table ' . self::TABLE . ' 2>/dev/null');

        return $listing->succeeded() ? $listing->output() : null;
    }

    /**
     * @param list<string> $addresses
     */
    private function ruleset(array $addresses, string $marker): string
    {
        $rules = [];
        foreach (['ip' => FILTER_FLAG_IPV4, 'ip6' => FILTER_FLAG_IPV6] as $family => $flag) {
            $matching = array_filter($addresses, static fn (string $address): bool => filter_var($address, FILTER_VALIDATE_IP, $flag) !== false);
            if ($matching !== []) {
                $rules[] = sprintf('%s daddr { %s } tcp dport != 53 reject with tcp reset comment "%s"', $family, implode(', ', $matching), $marker);
            }
        }

        // Declaring the table before deleting it makes the delete work on the first run too.
        // nft applies the whole file as one transaction, so the old rules stay until the new ones are in.
        return "table " . self::TABLE . "\n"
            . "delete table " . self::TABLE . "\n"
            . "table " . self::TABLE . " {\n"
            . "\tchain output {\n"
            . "\t\ttype filter hook output priority filter; policy accept;\n"
            . "\t\t" . implode("\n\t\t", $rules) . "\n"
            . "\t}\n"
            . "}\n";
    }
}
