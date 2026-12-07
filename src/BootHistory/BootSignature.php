<?php

declare(strict_types=1);

namespace WorkLog\BootHistory;

use RuntimeException;
use WorkLog\System\AtomicFile;

/**
 * Signs boot records with a secret key only root can read, and checks them with the public key, which
 * anyone can read. So without sudo, no one can make a row that passes the check.
 */
final class BootSignature
{
    private ?string $secretKey = null;

    public function __construct(private readonly string $secretKeyPath, private readonly string $publicKeysPath)
    {
    }

    /**
     * @return string the signature, hex encoded
     */
    public function sign(string $message): string
    {
        $this->secretKey ??= $this->loadOrCreateSecretKey();

        return bin2hex(sodium_crypto_sign_detached($message, $this->secretKey));
    }

    public function verify(string $message, string $signature): bool
    {
        if (!preg_match('/^[0-9a-f]{128}$/', $signature)) {
            return false;
        }

        $binarySignature = (string) hex2bin($signature);
        foreach ($this->publicKeys() as $publicKey) {
            if (sodium_crypto_sign_verify_detached($binarySignature, $message, $publicKey)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<string> every public key there was, oldest first
     */
    public function publicKeys(): array
    {
        $publicKeys = [];
        foreach (explode("\n", $this->readFile($this->publicKeysPath)) as $line) {
            if (preg_match('/^[0-9a-f]{64}$/', trim($line))) {
                $publicKeys[] = (string) hex2bin(trim($line));
            }
        }

        return $publicKeys;
    }

    private function loadOrCreateSecretKey(): string
    {
        $secretKey = trim($this->readFile($this->secretKeyPath));
        if (preg_match('/^[0-9a-f]{128}$/', $secretKey)) {
            return (string) hex2bin($secretKey);
        }

        // A lost key cannot be recovered, so a new one is made. Its public key is added to the list
        // rather than replacing it, so that the rows signed with the old key still pass the check.
        $keyPair = sodium_crypto_sign_keypair();
        $publicKeys = $this->readFile($this->publicKeysPath);
        $publicKeys .= bin2hex(sodium_crypto_sign_publickey($keyPair)) . "\n";
        $secretKey = sodium_crypto_sign_secretkey($keyPair);

        if (!AtomicFile::write($this->publicKeysPath, $publicKeys, 0644) || !AtomicFile::write($this->secretKeyPath, bin2hex($secretKey) . "\n", 0600)) {
            throw new RuntimeException("Could not save the signing key in $this->secretKeyPath");
        }

        return $secretKey;
    }

    private function readFile(string $path): string
    {
        $contents = is_readable($path) ? file_get_contents($path) : false;

        return $contents === false ? '' : $contents;
    }
}
