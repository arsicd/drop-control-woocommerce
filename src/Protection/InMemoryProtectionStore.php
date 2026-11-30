<?php

declare(strict_types=1);

namespace DropControl\Woo\Protection;

final class InMemoryProtectionStore implements ProtectionStore
{
    /**
     * @var array{kind:string, items:array<string, array<string, mixed>>, fetchedAt:int, reason:?string, lastFailedAt:?int}|null
     */
    private ?array $state = null;

    public function load(): ?array
    {
        return $this->state;
    }

    public function save(array $state): void
    {
        $this->state = $state;
    }
}
