<?php

declare(strict_types=1);

namespace DropControl\Woo\Config;

use DropControl\Woo\Protocol\PurposeKey;

final class PartnerConfig
{
    public function __construct(
        public readonly string $tenantId,
        public readonly string $slug,
        public readonly string $adminOrigin,
        public readonly string $shopperOrigin,
        private readonly string $rootSecretBytes,
    ) {
    }

    public function adminCredential(): string
    {
        return PurposeKey::derive($this->rootSecretBytes, PurposeKey::ADMIN, $this->tenantId);
    }

    public function settlementCredential(): string
    {
        return PurposeKey::derive($this->rootSecretBytes, PurposeKey::SETTLEMENT, $this->tenantId);
    }
}
