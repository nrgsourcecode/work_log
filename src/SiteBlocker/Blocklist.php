<?php

declare(strict_types=1);

namespace WorkLog\SiteBlocker;

/**
 * What to block: domain names, each together with all its subdomains, and IP addresses.
 */
final readonly class Blocklist
{
    private const DOMAIN_PATTERN = '/^(?=.{1,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z](?:[a-z0-9-]{0,61}[a-z0-9])?$/';

    /**
     * @param list<string> $domains
     * @param list<string> $ipAddresses
     */
    private function __construct(public array $domains, public array $ipAddresses)
    {
    }

    /**
     * @param iterable<mixed> $entries domain names, urls or IP addresses, in any mix
     * @param ?callable(mixed): void $onInvalid called for every entry that is none of those
     */
    public static function parse(iterable $entries, ?callable $onInvalid = null): self
    {
        $domains = [];
        $ipAddresses = [];

        foreach ($entries as $entry) {
            $target = self::normalize($entry);
            if ($target === null) {
                if ($onInvalid !== null) {
                    $onInvalid($entry);
                }
                continue;
            }

            if (self::isIpAddress($target)) {
                $ipAddresses[$target] = true;
            } else {
                $domains[$target] = true;
            }
        }

        $domains = array_map('strval', array_keys($domains));
        $ipAddresses = array_map('strval', array_keys($ipAddresses));
        sort($domains);
        sort($ipAddresses);

        return new self($domains, $ipAddresses);
    }

    /**
     * @return list<string>
     */
    public function all(): array
    {
        return [...$this->domains, ...$this->ipAddresses];
    }

    public static function isIpAddress(string $target): bool
    {
        return filter_var($target, FILTER_VALIDATE_IP) !== false;
    }

    /**
     * @return string the target as the host part of a url, which puts IPv6 addresses in brackets
     */
    public static function urlHost(string $target): string
    {
        return filter_var($target, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false ? "[$target]" : $target;
    }

    private static function normalize(mixed $entry): ?string
    {
        if (!is_string($entry)) {
            return null;
        }

        $entry = strtolower(trim($entry));
        $host = str_contains($entry, '/') || str_contains($entry, '[') ? parse_url(str_contains($entry, '://') ? $entry : "http://$entry", PHP_URL_HOST) : $entry;
        if (!is_string($host) || $host === '') {
            return null;
        }

        $address = trim($host, '[]');
        if (self::isIpAddress($address)) {
            return (string) inet_ntop((string) inet_pton($address));
        }

        // "chess.com:443" and "chess.com." are still chess.com; "www." is dropped because every subdomain is blocked anyway.
        $host = rtrim(explode(':', $host)[0], '.');
        if (self::isIpAddress($host)) {
            return $host;
        }

        if (str_starts_with($host, 'www.')) {
            $host = substr($host, 4);
        }

        return preg_match(self::DOMAIN_PATTERN, $host) === 1 ? $host : null;
    }
}
