<?php

declare(strict_types=1);

namespace DropControl\Woo\Settlement;

use DropControl\Woo\Config\PartnerConfig;
use DropControl\Woo\Http\CurlTransport;
use DropControl\Woo\Http\HttpRequest;
use DropControl\Woo\Http\Transport;

final class SettlementClient
{
    public const CONVERTED = 'converted';
    public const RELEASED = 'released';

    public function __construct(
        private readonly PartnerConfig $config,
        private readonly Transport $transport = new CurlTransport(),
    ) {
    }

    /**
     * @param list<string> $tokens
     */
    public function settleOnce(string $eventId, string $kind, array $tokens): SettlementResult
    {
        if ($kind !== self::CONVERTED && $kind !== self::RELEASED) {
            return new SettlementResult(false, [], SettlementResult::REFUSED, false);
        }

        $payload = json_encode([
            'tenant' => $this->config->slug,
            'eventId' => $eventId,
            'kind' => $kind,
            'tokens' => array_values($tokens),
        ]);

        $response = $this->transport->send(HttpRequest::postJson(
            $this->config->adminOrigin . '/partner/settlement',
            ['Authorization: Bearer ' . $this->config->settlementCredential()],
            $payload === false ? null : $payload,
        ));

        if ($response->isNetworkError()) {
            return new SettlementResult(false, [], SettlementResult::UNREACHABLE, true);
        }

        if ($response->status === 401) {
            return new SettlementResult(false, [], SettlementResult::UNAUTHENTICATED, false);
        }

        if (in_array($response->status, [502, 503, 504], true)) {
            return new SettlementResult(false, [], SettlementResult::UNAVAILABLE, true);
        }

        if ($response->status !== 200) {
            return new SettlementResult(false, [], SettlementResult::REFUSED, false);
        }

        $body = $response->json();

        if (!is_array($body) || ($body['ok'] ?? null) !== true) {
            return new SettlementResult(false, [], SettlementResult::REFUSED, false);
        }

        return new SettlementResult(true, $this->flatten($body['events'] ?? []), null, false);
    }

    /**
     * @param list<string> $tokens
     */
    public function settle(string $eventId, string $kind, array $tokens, int $attempts = 3, int $delayMs = 250): SettlementResult
    {
        $attempts = max(1, $attempts);
        $last = new SettlementResult(false, [], SettlementResult::UNREACHABLE, true);

        for ($attempt = 1; $attempt <= $attempts; $attempt++) {
            $last = $this->settleOnce($eventId, $kind, $tokens);

            if ($last->ok || !$last->retryable) {
                return $last;
            }

            if ($attempt < $attempts && $delayMs > 0) {
                usleep($delayMs * $attempt * 1000);
            }
        }

        return $last;
    }

    /**
     * @param mixed $events
     * @return list<array<string, mixed>>
     */
    private function flatten(mixed $events): array
    {
        if (!is_array($events)) {
            return [];
        }

        $tokens = [];

        foreach ($events as $event) {
            if (!is_array($event)) {
                continue;
            }

            foreach ((array) ($event['tokens'] ?? []) as $token) {
                if (is_array($token)) {
                    $tokens[] = $token;
                }
            }
        }

        return $tokens;
    }
}
