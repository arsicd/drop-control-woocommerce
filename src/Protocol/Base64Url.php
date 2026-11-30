<?php

declare(strict_types=1);

namespace DropControl\Woo\Protocol;

final class Base64Url
{
    private const ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789-_';

    public static function encode(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    public static function decode(string $value): ?string
    {
        if (strspn($value, self::ALPHABET) !== strlen($value)) {
            return null;
        }

        $length = strlen($value);
        $mod = $length % 4;

        if ($mod === 1) {
            return null;
        }

        if ($mod === 2) {
            $index = strpos(self::ALPHABET, $value[$length - 1]);
            if ($index === false || ($index & 0x0f) !== 0) {
                return null;
            }
        }

        if ($mod === 3) {
            $index = strpos(self::ALPHABET, $value[$length - 1]);
            if ($index === false || ($index & 0x03) !== 0) {
                return null;
            }
        }

        $padded = strtr($value, '-_', '+/') . str_repeat('=', (4 - $mod) % 4);
        $decoded = base64_decode($padded, true);

        return $decoded === false ? null : $decoded;
    }
}
