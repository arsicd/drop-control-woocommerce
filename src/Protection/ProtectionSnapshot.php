<?php

declare(strict_types=1);

namespace DropControl\Woo\Protection;

final class ProtectionSnapshot
{
    public const READY = 'ready';
    public const STALE = 'stale';
    public const UNAVAILABLE = 'unavailable';

    /**
     * @param array<string, array<string, mixed>> $items
     */
    public function __construct(
        public readonly string $kind,
        public readonly array $items = [],
        public readonly int $fetchedAt = 0,
        public readonly ?string $reason = null,
    ) {
    }

    /**
     * @return array<string, mixed>|null
     */
    public function item(string $itemRef): ?array
    {
        $item = $this->items[$itemRef] ?? null;

        return is_array($item) ? $item : null;
    }
}
