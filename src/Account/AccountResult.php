<?php

declare(strict_types=1);

namespace DropControl\Woo\Account;

final class AccountResult
{
    public const UNPAIRED = 'unpaired';
    public const MISCONFIGURED = 'misconfigured';
    public const UNAUTHENTICATED = 'unauthenticated';
    public const UNAVAILABLE = 'unavailable';
    public const UNREACHABLE = 'unreachable';
    public const UNEXPECTED = 'unexpected';

    /**
     * @param array<string, mixed>|null $account
     */
    public function __construct(
        public readonly bool $ok,
        public readonly ?array $account = null,
        public readonly ?string $reason = null,
        public readonly int $status = 0,
        public readonly ?string $error = null,
    ) {
    }
}
