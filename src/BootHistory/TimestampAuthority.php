<?php

declare(strict_types=1);

namespace WorkLog\BootHistory;

use RuntimeException;

/**
 * A timestamp authority (RFC 3161): sent a hash, it signs the hash together with the time it received it. It sees
 * only the hash, which tells it nothing about the row, and the address the request comes from, when.
 */
final readonly class TimestampAuthority
{
    // The root service waits for the reply, and the site blocker runs in the same loop.
    private const CONNECT_TIMEOUT_SECONDS = 5;
    private const TIMEOUT_SECONDS = 10;

    /**
     * @param string $name for the history and its problems, such as DigiCert
     * @param string $url where it takes requests; plain HTTP is enough, as the reply is signed
     */
    public function __construct(public string $name, private string $url)
    {
    }

    /**
     * Its reply, checked only for what it says; TimestampVerifier checks the signature.
     *
     * @param string $hash SHA-256, hex encoded
     * @throws RuntimeException when it cannot be reached, refuses, or replies with a timestamp of something else
     */
    public function stamp(string $hash): TimestampToken
    {
        $curl = curl_init($this->url);
        curl_setopt_array($curl, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => TimestampToken::request($hash),
            CURLOPT_HTTPHEADER => ['Content-Type: application/timestamp-query'],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => self::CONNECT_TIMEOUT_SECONDS,
            CURLOPT_TIMEOUT => self::TIMEOUT_SECONDS,
            CURLOPT_PROTOCOLS_STR => 'http,https',
        ]);
        $reply = curl_exec($curl);
        $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        if (!is_string($reply)) {
            // The general message, not curl_error()'s, which has the milliseconds it waited: the same error, offline,
            // is then logged once.
            throw new RuntimeException("$this->name: " . curl_strerror(curl_errno($curl)));
        }
        if ($status !== 200) {
            throw new RuntimeException("$this->name: HTTP $status");
        }

        try {
            $token = TimestampToken::fromReply($reply);
        } catch (RuntimeException $exception) {
            throw new RuntimeException("$this->name: {$exception->getMessage()}", 0, $exception);
        }
        if ($token->hash !== $hash) {
            throw new RuntimeException("$this->name: the timestamp is of another hash");
        }

        return $token;
    }
}
