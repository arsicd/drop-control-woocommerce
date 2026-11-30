<?php

declare(strict_types=1);

namespace DropControl\Woo\Protection;

use DropControl\Woo\Config\PartnerConfig;
use DropControl\Woo\Http\CurlTransport;
use DropControl\Woo\Http\HttpRequest;
use DropControl\Woo\Http\Transport;
use stdClass;

final class ProtectionService
{
    private \Closure $clock;

    private ProtectionStore $store;

    public function __construct(
        private readonly PartnerConfig $config,
        private readonly Transport $transport = new CurlTransport(),
        ?ProtectionStore $store = null,
        ?\Closure $clock = null,
        private readonly int $ttlSeconds = 30,
        private readonly int $failureTtlSeconds = 2,
    ) {
        $this->clock = $clock ?? static fn (): int => time();
        $this->store = $store ?? new InMemoryProtectionStore();
    }

    public function current(): ProtectionSnapshot
    {
        $state = $this->load();

        return new ProtectionSnapshot($state['kind'], $state['items'], $state['fetchedAt'], $state['reason']);
    }

    public function read(bool $force = false): ProtectionSnapshot
    {
        $state = $this->load();
        $now = ($this->clock)();

        if (!$force && $state['kind'] === ProtectionSnapshot::READY && $now - $state['fetchedAt'] < $this->ttlSeconds) {
            return new ProtectionSnapshot($state['kind'], $state['items'], $state['fetchedAt'], $state['reason']);
        }

        if (
            !$force
            && $state['kind'] !== ProtectionSnapshot::READY
            && $state['lastFailedAt'] !== null
            && $now - $state['lastFailedAt'] < $this->failureTtlSeconds
        ) {
            return new ProtectionSnapshot($state['kind'], $state['items'], $state['fetchedAt'], $state['reason']);
        }

        return $this->refresh($state);
    }

    /**
     * @param array{kind:string, items:array<string, array<string, mixed>>, fetchedAt:int, reason:?string, lastFailedAt:?int} $prior
     */
    private function refresh(array $prior): ProtectionSnapshot
    {
        $url = $this->config->shopperOrigin . '/partner/' . rawurlencode($this->config->slug) . '/protection';
        $response = $this->transport->send(HttpRequest::get($url));

        if ($response->status === 200) {
            $items = $this->parseItems($response->body);

            if ($items !== null) {
                return $this->commit(ProtectionSnapshot::READY, $items, ($this->clock)(), null, null);
            }

            return $this->degrade($prior, 'unavailable');
        }

        if ($response->status === 404) {
            return $this->degrade($prior, 'unknown_tenant');
        }

        return $this->degrade($prior, $response->isNetworkError() ? 'unreachable' : 'unavailable');
    }

    /**
     * @param array{kind:string, items:array<string, array<string, mixed>>, fetchedAt:int, reason:?string, lastFailedAt:?int} $prior
     */
    private function degrade(array $prior, string $reason): ProtectionSnapshot
    {
        $failedAt = ($this->clock)();

        if ($prior['kind'] === ProtectionSnapshot::READY || $prior['kind'] === ProtectionSnapshot::STALE) {
            return $this->commit(ProtectionSnapshot::STALE, $prior['items'], $prior['fetchedAt'], $reason, $failedAt);
        }

        return $this->commit(ProtectionSnapshot::UNAVAILABLE, [], 0, $reason, $failedAt);
    }

    /**
     * @param array<string, array<string, mixed>> $items
     */
    private function commit(string $kind, array $items, int $fetchedAt, ?string $reason, ?int $failedAt): ProtectionSnapshot
    {
        $this->store()->save([
            'kind' => $kind,
            'items' => $items,
            'fetchedAt' => $fetchedAt,
            'reason' => $reason,
            'lastFailedAt' => $failedAt,
        ]);

        return new ProtectionSnapshot($kind, $items, $fetchedAt, $reason);
    }

    /**
     * @return array{kind:string, items:array<string, array<string, mixed>>, fetchedAt:int, reason:?string, lastFailedAt:?int}
     */
    private function load(): array
    {
        $state = $this->store()->load();

        if ($state === null) {
            return [
                'kind' => ProtectionSnapshot::UNAVAILABLE,
                'items' => [],
                'fetchedAt' => 0,
                'reason' => 'unreachable',
                'lastFailedAt' => null,
            ];
        }

        return $state;
    }

    private function store(): ProtectionStore
    {
        return $this->store;
    }

    /**
     * @return array<string, array<string, mixed>>|null
     */
    private function parseItems(string $body): ?array
    {
        try {
            $decoded = json_decode($body, false, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }

        if (!$decoded instanceof stdClass || ($decoded->ok ?? null) !== true) {
            return null;
        }

        $items = $decoded->items ?? null;

        if (!$items instanceof stdClass) {
            return null;
        }

        $normalized = [];

        foreach (get_object_vars($items) as $ref => $item) {
            if (!$item instanceof stdClass) {
                return null;
            }

            $normalized[(string) $ref] = self::toArray($item);
        }

        return $normalized;
    }

    /**
     * @return array<string, mixed>
     */
    private static function toArray(stdClass $value): array
    {
        $out = [];

        foreach (get_object_vars($value) as $key => $item) {
            $out[(string) $key] = $item instanceof stdClass ? self::toArray($item) : $item;
        }

        return $out;
    }
}
