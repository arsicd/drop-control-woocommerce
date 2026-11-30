<?php

declare(strict_types=1);

namespace DropControl\Woo\Protection;

interface ProtectionStore
{
    /**
     * @return array{kind:string, items:array<string, array<string, mixed>>, fetchedAt:int, reason:?string, lastFailedAt:?int}|null
     */
    public function load(): ?array;

    /**
     * @param array{kind:string, items:array<string, array<string, mixed>>, fetchedAt:int, reason:?string, lastFailedAt:?int} $state
     */
    public function save(array $state): void;
}
