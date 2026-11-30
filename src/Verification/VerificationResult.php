<?php

declare(strict_types=1);

namespace DropControl\Woo\Verification;

final class VerificationResult
{
    public const UNPAIRED = 'unpaired';
    public const MISCONFIGURED = 'misconfigured';
    public const WRONG_TENANT = 'wrong_tenant';
    public const DROP_NOT_FOUND = 'drop_not_found';
    public const VERIFIER_MISSING = 'verifier_missing';
    public const VERIFIER_UNAVAILABLE = 'verifier_unavailable';
    public const ITEM_NOT_IN_DROP = 'item_not_in_drop';
    public const ITEM_MISMATCH = 'item_mismatch';
    public const QUANTITY_MISMATCH = 'quantity_mismatch';

    public function __construct(
        public readonly bool $ok,
        public readonly ?array $admission = null,
        public readonly ?array $drop = null,
        public readonly ?string $reason = null,
        public readonly ?string $error = null,
        public readonly ?string $unverifiedItemRef = null,
        public readonly ?int $unverifiedQuantity = null,
        public readonly bool $directBuyAllowed = false,
    ) {
    }

    public static function verified(array $admission, array $drop): self
    {
        return new self(true, $admission, $drop);
    }

    public static function rejected(
        string $reason,
        string $error,
        ?string $unverifiedItemRef = null,
        ?int $unverifiedQuantity = null,
        bool $directBuyAllowed = false,
    ): self {
        return new self(false, null, null, $reason, $error, $unverifiedItemRef, $unverifiedQuantity, $directBuyAllowed);
    }
}
