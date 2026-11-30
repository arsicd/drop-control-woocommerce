<?php

declare(strict_types=1);

namespace DropControl\Woo\Storefront;

final class Decision
{
    public const UNPAIRED = 'unpaired';
    public const UNPROTECTED = 'unprotected';
    public const PROTECTED = 'protected';
    public const UNAVAILABLE = 'protection_unavailable';
    public const MISCONFIGURED = 'misconfigured';

    private const ENTRY_PATTERN = '#^https?://#i';

    private function __construct(
        public readonly string $itemRef,
        public readonly bool $allowed,
        public readonly string $reason,
        public readonly ?string $state = null,
        public readonly ?string $entryUrl = null,
        public readonly ?string $dropName = null,
    ) {
    }

    public static function allowed(string $itemRef, string $reason): self
    {
        return new self($itemRef, true, $reason);
    }

    public static function refused(string $itemRef, string $reason, ?array $item = null): self
    {
        $entryUrl = $item['entryUrl'] ?? null;
        $state = $item['state'] ?? null;
        $name = $item['name'] ?? null;

        return new self(
            $itemRef,
            false,
            $reason,
            is_string($state) ? $state : null,
            is_string($entryUrl) && preg_match(self::ENTRY_PATTERN, $entryUrl) === 1 ? $entryUrl : null,
            is_string($name) ? $name : null,
        );
    }
}
