<?php

declare(strict_types=1);

namespace DropControl\Woo\WordPress;

final class SecretBox
{
    private const CIPHER_PREFIX = 'dcs1_';
    private const KEY_INFO = 'drop-control/woocommerce/secret-box/v1';

    public static function encrypt(string $plaintext): ?string
    {
        if (!function_exists('sodium_crypto_secretbox')) {
            return null;
        }

        $key = self::key();
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $cipher = sodium_crypto_secretbox($plaintext, $nonce, $key);

        return self::CIPHER_PREFIX . self::b64encode($nonce . $cipher);
    }

    public static function decrypt(string $stored): ?string
    {
        if (!str_starts_with($stored, self::CIPHER_PREFIX) || !function_exists('sodium_crypto_secretbox_open')) {
            return null;
        }

        $raw = self::b64decode(substr($stored, strlen(self::CIPHER_PREFIX)));

        if ($raw === null || strlen($raw) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) {
            return null;
        }

        $nonce = substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $cipher = substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $plain = sodium_crypto_secretbox_open($cipher, $nonce, self::key());

        return $plain === false ? null : $plain;
    }

    private static function key(): string
    {
        return sodium_crypto_generichash(self::KEY_INFO . '|' . wp_salt('auth'), '', SODIUM_CRYPTO_SECRETBOX_KEYBYTES);
    }

    private static function b64encode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    private static function b64decode(string $value): ?string
    {
        $padded = strtr($value, '-_', '+/');
        $padded .= str_repeat('=', (4 - (strlen($padded) % 4)) % 4);
        $raw = base64_decode($padded, true);

        return $raw === false ? null : $raw;
    }
}
