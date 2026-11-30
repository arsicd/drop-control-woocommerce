<?php

declare(strict_types=1);

namespace DropControl\Woo\Settlement;

final class SettlementResult
{
    public const UNAUTHENTICATED = 'unauthenticated';
    public const REFUSED = 'refused';
    public const UNAVAILABLE = 'unavailable';
    public const UNREACHABLE = 'unreachable';

    /**
     * @param list<array<string, mixed>> $tokens flat per-token outcomes
     */
    public function __construct(
        public readonly bool $ok,
        public readonly array $tokens = [],
        public readonly ?string $reason = null,
        public readonly bool $retryable = false,
    ) {
    }
}
