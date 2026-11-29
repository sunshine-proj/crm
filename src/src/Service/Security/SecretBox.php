<?php

namespace App\Service\Security;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Encrypts connector and provider secrets at rest (libsodium secretbox, a fresh nonce per value). The key is derived
 * from the application secret, so rotating APP_SECRET makes stored secrets unreadable: set them again afterwards.
 * Secrets are never returned by the API; only their last four characters are shown.
 */
final class SecretBox
{
    private const PREFIX = 'sb1:';

    private readonly string $key;

    public function __construct(#[Autowire('%kernel.secret%')] string $applicationSecret)
    {
        $this->key = sodium_crypto_generichash('crm-secretbox-v1', hash('sha256', $applicationSecret, true), SODIUM_CRYPTO_SECRETBOX_KEYBYTES);
    }

    public function seal(string $secret): string
    {
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);

        return self::PREFIX.base64_encode($nonce.sodium_crypto_secretbox($secret, $nonce, $this->key));
    }

    public function open(string $sealed): string
    {
        $raw = str_starts_with($sealed, self::PREFIX) ? base64_decode(substr($sealed, strlen(self::PREFIX)), true) : false;
        if ($raw === false || strlen($raw) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) {
            throw new \RuntimeException('A stored secret cannot be read; set it again.');
        }
        $plain = sodium_crypto_secretbox_open(substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), $this->key);
        if ($plain === false) {
            throw new \RuntimeException('A stored secret cannot be read (was APP_SECRET changed?); set it again.');
        }

        return $plain;
    }

    /** A new random secret for signing (URL-safe, 256 bits). */
    public static function generate(string $prefix = ''): string
    {
        return $prefix.rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    }

    /** HMAC-SHA256 signature header value over "timestamp.body". */
    public static function sign(string $secret, int $timestamp, string $body): string
    {
        return sprintf('t=%d,v1=%s', $timestamp, hash_hmac('sha256', $timestamp.'.'.$body, $secret));
    }

    /** Checks a signature header in constant time, within the tolerance in seconds. */
    public static function verify(string $secret, ?string $header, string $body, int $now, int $tolerance = 300): bool
    {
        if ($header === null || preg_match('/^t=(\d{1,12}),v1=([a-f0-9]{64})$/D', trim($header), $match) !== 1) {
            return false;
        }
        if (abs($now - (int) $match[1]) > $tolerance) {
            return false;
        }

        return hash_equals(hash_hmac('sha256', $match[1].'.'.$body, $secret), $match[2]);
    }
}
