<?php

declare(strict_types=1);

namespace DropControl\Woo\Config;

use DropControl\Woo\Protocol\PurposeKey;

final class ConfigOutcome
{
    public const UNPAIRED = 'unpaired';
    public const PAIRED = 'paired';
    public const MISCONFIGURED = 'misconfigured';

    public const DEFAULT_ADMIN_ORIGIN = 'https://dropmvp-admin-production.workflows.win';
    public const DEFAULT_SHOPPER_ORIGIN = 'https://dropmvp-shop-production.workflows.win';

    private const TENANT_PREFIX = 'partner:';
    private const SLUG_PATTERN = '/^[a-z0-9](?:[a-z0-9-]{0,62}[a-z0-9])?\z/';

    private function __construct(
        public readonly string $status,
        public readonly ?PartnerConfig $config = null,
        public readonly ?string $code = null,
        public readonly ?string $error = null,
    ) {
    }

    /**
     * @param array<string, mixed> $env
     * @param array{adminOrigin?:string, shopperOrigin?:string} $defaults
     */
    public static function load(array $env, array $defaults = []): self
    {
        $tenantId = self::value($env, 'DC_TENANT_ID');
        $rootSecret = self::value($env, 'DC_ROOT_SECRET');

        if ($tenantId === '' && $rootSecret === '') {
            return new self(self::UNPAIRED);
        }

        if ($tenantId === '' || $rootSecret === '') {
            return new self(self::MISCONFIGURED, null, 'missing', 'DC_TENANT_ID and DC_ROOT_SECRET are required');
        }

        if (!str_starts_with($tenantId, self::TENANT_PREFIX) || strlen($tenantId) === strlen(self::TENANT_PREFIX)) {
            return new self(self::MISCONFIGURED, null, 'bad_tenant', 'DC_TENANT_ID must be a partner tenant (partner:<slug>)');
        }

        $slug = substr($tenantId, strlen(self::TENANT_PREFIX));

        if (preg_match(self::SLUG_PATTERN, $slug) !== 1) {
            return new self(self::MISCONFIGURED, null, 'bad_tenant', 'DC_TENANT_ID slug must be 1-64 lowercase alphanumeric or hyphen characters');
        }

        $rootBytes = PurposeKey::rootSecretFromWire($rootSecret);

        if ($rootBytes === null) {
            return new self(self::MISCONFIGURED, null, 'bad_secret', 'DC_ROOT_SECRET is not a valid pairing secret');
        }

        $adminOrigin = self::origin($env, 'DC_ADMIN_ORIGIN', $defaults['adminOrigin'] ?? null, self::DEFAULT_ADMIN_ORIGIN);
        $shopperOrigin = self::origin($env, 'DC_SHOPPER_ORIGIN', $defaults['shopperOrigin'] ?? null, self::DEFAULT_SHOPPER_ORIGIN);

        return new self(
            self::PAIRED,
            new PartnerConfig($tenantId, $slug, $adminOrigin, $shopperOrigin, $rootBytes),
        );
    }

    public function paired(): bool
    {
        return $this->status === self::PAIRED;
    }

    /**
     * @param array<string, mixed> $env
     */
    private static function value(array $env, string $key): string
    {
        $raw = $env[$key] ?? '';

        return is_string($raw) ? trim($raw) : '';
    }

    /**
     * @param array<string, mixed> $env
     */
    private static function origin(array $env, string $key, mixed $default, string $fallback): string
    {
        $value = self::value($env, $key);

        if ($value === '' && is_string($default)) {
            $value = trim($default);
        }

        if ($value === '') {
            $value = $fallback;
        }

        return rtrim($value, '/');
    }
}
