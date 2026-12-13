<?php

declare(strict_types=1);

namespace WorkLog\BootHistory;

use DateTimeImmutable;
use DateTimeZone;
use RuntimeException;

/**
 * A timestamp authority's reply to a request (RFC 3161): its signature covers a hash and the time the authority
 * received it. Reading the hash and the time out of it, as this class does, checks nothing; TimestampVerifier checks
 * the signature.
 */
final readonly class TimestampToken
{
    private const SEQUENCE = 0x30;
    private const INTEGER = 0x02;
    private const OCTET_STRING = 0x04;
    private const OBJECT_IDENTIFIER = 0x06;
    private const GENERALIZED_TIME = 0x18;
    private const CONTEXT_0 = 0xa0;

    // 2.16.840.1.101.3.4.2.1
    private const SHA256 = "\x60\x86\x48\x01\x65\x03\x04\x02\x01";
    // 1.2.840.113549.1.9.16.1.4
    private const TST_INFO = "\x2a\x86\x48\x86\xf7\x0d\x01\x09\x10\x01\x04";

    /**
     * @param string $der the whole reply (TimeStampResp), DER encoded, as the authority sent it
     * @param string $hash the SHA-256 hash it covers, hex encoded
     * @param float $time when the authority received the hash, in seconds since the epoch
     */
    private function __construct(public string $der, public string $hash, public float $time)
    {
    }

    /**
     * The request for a timestamp of a SHA-256 hash (TimeStampReq): version 1, the hash, and asking for the
     * authority's certificate in the reply - which TimestampVerifier needs - without a nonce or a policy.
     *
     * @param string $hash hex encoded
     */
    public static function request(string $hash): string
    {
        if (!preg_match('/^[0-9a-f]{64}$/', $hash)) {
            throw new RuntimeException("Not a SHA-256 hash: $hash");
        }

        return "\x30\x39\x02\x01\x01\x30\x31\x30\x0d\x06\x09" . self::SHA256 . "\x05\x00\x04\x20" . hex2bin($hash) . "\x01\x01\xff";
    }

    /**
     * @throws RuntimeException when it is not a reply that grants a timestamp of a SHA-256 hash
     */
    public static function fromReply(string $der): self
    {
        [$status, $token] = self::children(self::content($der, self::SEQUENCE)) + [null, null];
        $statusParts = self::children(self::content($status ?? '', self::SEQUENCE));
        // 0: granted; 1: granted with changes to what was asked
        if (!in_array(self::content($statusParts[0] ?? '', self::INTEGER), ["\x00", "\x01"], true)) {
            $text = isset($statusParts[1]) && ord($statusParts[1][0]) === self::SEQUENCE
                ? implode(' ', array_map(static fn (string $part): string => self::content($part, ord($part[0])), self::children(self::content($statusParts[1], self::SEQUENCE))))
                : '';
            throw new RuntimeException('The timestamp was refused' . ($text === '' ? '.' : ": $text"));
        }
        if ($token === null) {
            throw new RuntimeException('The reply grants a timestamp but holds none.');
        }

        // ContentInfo, then SignedData, then the content it signs: the TSTInfo
        [, $signed] = self::children(self::content($token, self::SEQUENCE)) + [null, null];
        $signedData = self::children(self::content(self::content($signed ?? '', self::CONTEXT_0), self::SEQUENCE));
        [$contentType, $content] = self::children(self::content($signedData[2] ?? '', self::SEQUENCE)) + [null, null];
        if (self::content($contentType ?? '', self::OBJECT_IDENTIFIER) !== self::TST_INFO) {
            throw new RuntimeException('The reply holds something other than a timestamp.');
        }
        $info = self::children(self::content(self::content(self::content($content ?? '', self::CONTEXT_0), self::OCTET_STRING), self::SEQUENCE));

        // version, policy, the hash (messageImprint), serial number, time
        [$algorithm, $hash] = self::children(self::content($info[2] ?? '', self::SEQUENCE)) + [null, null];
        $algorithmParts = self::children(self::content($algorithm ?? '', self::SEQUENCE));
        $hash = self::content($hash ?? '', self::OCTET_STRING);
        if (self::content($algorithmParts[0] ?? '', self::OBJECT_IDENTIFIER) !== self::SHA256 || strlen($hash) !== 32) {
            throw new RuntimeException('The timestamp is of something other than a SHA-256 hash.');
        }

        return new self($der, bin2hex($hash), self::time(self::content($info[4] ?? '', self::GENERALIZED_TIME)));
    }

    /**
     * @param string $time a GeneralizedTime in UTC: YYYYMMDDHHMMSS, maybe a fraction of a second, then Z
     */
    private static function time(string $time): float
    {
        if (!preg_match('/^(\d{14})(\.\d+)?Z$/', $time, $match)) {
            throw new RuntimeException("The timestamp's time cannot be read: $time");
        }
        $seconds = DateTimeImmutable::createFromFormat('!YmdHis', $match[1], new DateTimeZone('UTC'));
        if ($seconds === false) {
            throw new RuntimeException("The timestamp's time cannot be read: $time");
        }

        return (float) $seconds->getTimestamp() + (float) ('0' . ($match[2] ?? ''));
    }

    /**
     * @param string $element one element, whole: its tag, its length, and what it holds - nothing before or after
     * @return string what it holds; it must be a $tag
     */
    private static function content(string $element, int $tag): string
    {
        $children = $element === '' ? [] : self::children($element);
        if (count($children) !== 1 || ord($element[0]) !== $tag) {
            throw new RuntimeException('The timestamp reply is not what RFC 3161 describes.');
        }
        $length = ord($element[1]);

        return substr($element, 2 + ($length & 0x80 ? $length & 0x7f : 0));
    }

    /**
     * @return list<string> the elements, each whole with its tag and length, that $der holds one after another
     */
    private static function children(string $der): array
    {
        $children = [];
        $offset = 0;
        while ($offset < strlen($der)) {
            $start = $offset;
            $length = ord($der[$offset + 1] ?? throw new RuntimeException('The timestamp reply is cut short.'));
            $offset += 2;
            if ($length & 0x80) {
                $bytes = $length & 0x7f;
                if ($bytes < 1 || $bytes > 4 || $offset + $bytes > strlen($der)) {
                    throw new RuntimeException('The timestamp reply is not what RFC 3161 describes.');
                }
                $length = 0;
                for ($i = 0; $i < $bytes; $i++) {
                    $length = ($length << 8) | ord($der[$offset + $i]);
                }
                $offset += $bytes;
            }
            if ($offset + $length > strlen($der)) {
                throw new RuntimeException('The timestamp reply is cut short.');
            }
            $offset += $length;
            $children[] = substr($der, $start, $offset - $start);
        }

        return $children;
    }
}
