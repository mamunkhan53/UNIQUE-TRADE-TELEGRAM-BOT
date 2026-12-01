<?php
declare(strict_types=1);
namespace Novikov\Integrations;

use DomainException;

/** The master key exists only in the server environment, never in settings. */
final class Vault
{
    private static function key(): string
    {
        $hex = getenv('INTEGRATION_ENCRYPTION_KEY') ?: '';
        if (!preg_match('/^[a-fA-F0-9]{64}$/D', $hex)) {
            throw new DomainException('Secure settings require INTEGRATION_ENCRYPTION_KEY: 32 random bytes encoded as 64 hexadecimal characters in server Secrets.');
        }
        return hex2bin($hex);
    }

    public static function ready(): bool
    {
        try { self::key(); return true; } catch (DomainException) { return false; }
    }

    public static function seal(string $name, string $value): string
    {
        $nonce = random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
        return base64_encode($nonce . sodium_crypto_aead_xchacha20poly1305_ietf_encrypt(
            $value, 'unique-trade:integration:v1:' . $name, $nonce, self::key()
        ));
    }

    public static function open(string $name, string $encoded): string
    {
        $bytes = base64_decode($encoded, true);
        $size = SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES;
        if ($bytes === false || strlen($bytes) < $size + 16) {
            throw new DomainException('Encrypted integration configuration is unavailable; restore the correct server encryption key.');
        }
        $value = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(
            substr($bytes, $size), 'unique-trade:integration:v1:' . $name, substr($bytes, 0, $size), self::key()
        );
        if ($value === false) throw new DomainException('Encrypted integration configuration could not be authenticated.');
        return $value;
    }
}
