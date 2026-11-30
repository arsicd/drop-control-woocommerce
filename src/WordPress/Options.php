<?php

declare(strict_types=1);

namespace DropControl\Woo\WordPress;

use DropControl\Woo\Config\ConfigOutcome;
use DropControl\Woo\Protection\ProtectionService;
use DropControl\Woo\Protection\ProtectionStore;

final class Options implements ProtectionStore
{
    public const GROUP = 'dc_woo';
    public const TENANT_OPTION = 'dc_woo_tenant_id';
    public const SECRET_OPTION = 'dc_woo_root_secret';
    public const ADMIN_ORIGIN_OPTION = 'dc_woo_admin_origin';
    public const SHOPPER_ORIGIN_OPTION = 'dc_woo_shopper_origin';
    public const PROTECTION_OPTION = 'dc_woo_protection_state';

    private const SECRET_SENTINEL = '__stored__';

    public static function installed(): bool
    {
        return get_option(self::PROTECTION_OPTION, null) !== null;
    }

    public static function install(): void
    {
        add_option(self::PROTECTION_OPTION, [], '', false);
    }

    /**
     * @return array<string, mixed>
     */
    public static function env(): array
    {
        return [
            'DC_TENANT_ID' => self::setting(self::TENANT_OPTION, 'DC_TENANT_ID'),
            'DC_ROOT_SECRET' => self::secret(),
            'DC_ADMIN_ORIGIN' => self::setting(self::ADMIN_ORIGIN_OPTION, 'DC_ADMIN_ORIGIN'),
            'DC_SHOPPER_ORIGIN' => self::setting(self::SHOPPER_ORIGIN_OPTION, 'DC_SHOPPER_ORIGIN'),
        ];
    }

    public static function config(): ConfigOutcome
    {
        return ConfigOutcome::load(self::env());
    }

    public static function service(): ?ProtectionService
    {
        $config = self::config();

        if (!$config->paired() || $config->config === null) {
            return null;
        }

        return new ProtectionService($config->config, new WpHttpTransport(), new self());
    }

    public static function optionName(string $setting): string
    {
        return match ($setting) {
            'DC_TENANT_ID' => self::TENANT_OPTION,
            'DC_ADMIN_ORIGIN' => self::ADMIN_ORIGIN_OPTION,
            'DC_SHOPPER_ORIGIN' => self::SHOPPER_ORIGIN_OPTION,
            default => '',
        };
    }

    public static function secretConstantDefined(): bool
    {
        return defined('DC_ROOT_SECRET') && is_string(constant('DC_ROOT_SECRET')) && constant('DC_ROOT_SECRET') !== '';
    }

    public static function secret(): string
    {
        if (self::secretConstantDefined()) {
            return trim((string) constant('DC_ROOT_SECRET'));
        }

        $stored = get_option(self::SECRET_OPTION, '');

        if (!is_string($stored) || $stored === '') {
            return '';
        }

        return SecretBox::decrypt($stored) ?? '';
    }

    public static function storeSecret(string $plaintext): bool
    {
        if ($plaintext === '') {
            delete_option(self::SECRET_OPTION);

            return true;
        }

        $cipher = SecretBox::encrypt($plaintext);

        if ($cipher === null) {
            return false;
        }

        update_option(self::SECRET_OPTION, $cipher, false);

        return true;
    }

    public static function hasStoredSecret(): bool
    {
        $stored = get_option(self::SECRET_OPTION, '');

        return is_string($stored) && $stored !== '';
    }

    public static function secretSentinel(): string
    {
        return self::SECRET_SENTINEL;
    }

    public static function clearProtection(): void
    {
        delete_option(self::PROTECTION_OPTION);
        add_option(self::PROTECTION_OPTION, [], '', false);
    }

    /**
     * @return array{kind:string, items:array<string, array<string, mixed>>, fetchedAt:int, reason:?string, lastFailedAt:?int}|null
     */
    public function load(): ?array
    {
        $state = get_option(self::PROTECTION_OPTION, []);

        if (!is_array($state) || !isset($state['kind'])) {
            return null;
        }

        $identity = self::identity();

        if (($state['tenantId'] ?? null) !== $identity['tenantId']
            || ($state['shopperOrigin'] ?? null) !== $identity['shopperOrigin']
        ) {
            return null;
        }

        return [
            'kind' => (string) $state['kind'],
            'items' => is_array($state['items'] ?? null) ? $state['items'] : [],
            'fetchedAt' => (int) ($state['fetchedAt'] ?? 0),
            'reason' => isset($state['reason']) ? (string) $state['reason'] : null,
            'lastFailedAt' => isset($state['lastFailedAt']) ? (int) $state['lastFailedAt'] : null,
        ];
    }

    /**
     * @param array{kind:string, items:array<string, array<string, mixed>>, fetchedAt:int, reason:?string, lastFailedAt:?int} $state
     */
    public function save(array $state): void
    {
        update_option(self::PROTECTION_OPTION, $state + self::identity(), false);
    }

    /**
     * @return array{tenantId:string, shopperOrigin:string}
     */
    private static function identity(): array
    {
        return [
            'tenantId' => self::setting(self::TENANT_OPTION, 'DC_TENANT_ID'),
            'shopperOrigin' => self::setting(self::SHOPPER_ORIGIN_OPTION, 'DC_SHOPPER_ORIGIN'),
        ];
    }

    private static function setting(string $option, string $constant): string
    {
        if (defined($constant) && is_string(constant($constant))) {
            return trim(constant($constant));
        }

        $stored = get_option($option, '');

        return is_string($stored) ? trim($stored) : '';
    }
}
