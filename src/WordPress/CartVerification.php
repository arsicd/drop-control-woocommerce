<?php

declare(strict_types=1);

namespace DropControl\Woo\WordPress;

use DropControl\Woo\Verification\VerificationResult;

final class CartVerification
{
    public const CHECKOUT = 'checkout';

    public function __construct(
        public readonly bool $allowed,
        public readonly array $claims = [],
        public readonly ?string $reason = null,
        public readonly ?string $message = null,
    ) {
    }

    public static function refused(string $reason, string $message): self
    {
        return new self(false, [], $reason, $message);
    }

    public static function allowed(array $claims): self
    {
        return new self(true, $claims);
    }

    public static function refusalReason(string $reason): string
    {
        return match ($reason) {
            VerificationResult::QUANTITY_MISMATCH => 'quantity_locked',
            VerificationResult::DROP_NOT_FOUND => 'drop_ended',
            VerificationResult::MISCONFIGURED => 'misconfigured',
            VerificationResult::VERIFIER_UNAVAILABLE, VerificationResult::VERIFIER_MISSING => 'verification_unavailable',
            default => 'admission_invalid',
        };
    }
}
