<?php

declare(strict_types=1);

namespace DropControl\Woo\Protocol;

final class PurposeKey
{
    public const ADMIN = 'admin';
    public const SETTLEMENT = 'settlement';

    private const LABEL = 'drop-control/purpose-key/v1';
    private const PREFIX = 'dck1_';
    private const ROOT_SECRET_BYTES = 32;

    public static function rootSecretFromWire(string $value): ?string
    {
        $bytes = Base64Url::decode($value);

        if ($bytes === null || strlen($bytes) !== self::ROOT_SECRET_BYTES) {
            return null;
        }

        return $bytes;
    }

    public static function derive(string $rootSecret, string $purpose, string $tenantId): string
    {
        $mac = hash_hmac('sha256', self::LABEL . '/' . $purpose . '/' . $tenantId, $rootSecret, true);

        return self::PREFIX . Base64Url::encode($mac);
    }
}
