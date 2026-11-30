<?php

declare(strict_types=1);

namespace DropControl\Woo\WordPress;

final class ClaimResult
{
    public const OK = 'ok';
    public const DUPLICATE = 'duplicate_token';
    public const RELEASED = 'token_released';
    public const CONFLICT = 'token_in_use';
    public const UNRESOLVED = 'unresolved';
    public const STORE_UNAVAILABLE = 'store_unavailable';

    public function __construct(
        public readonly bool $ok,
        public readonly string $reason,
        public readonly ?string $tokenId = null,
    ) {
    }
}
