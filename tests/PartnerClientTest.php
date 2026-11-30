<?php

declare(strict_types=1);

namespace DropControl\Woo\Tests;

use DropControl\Woo\Account\AccountClient;
use DropControl\Woo\Account\AccountResult;
use DropControl\Woo\Config\ConfigOutcome;
use DropControl\Woo\Http\HttpRequest;
use DropControl\Woo\Http\HttpResponse;
use DropControl\Woo\Http\Transport;
use DropControl\Woo\Protection\InMemoryProtectionStore;
use DropControl\Woo\Protection\ProtectionService;
use DropControl\Woo\Protection\ProtectionSnapshot;
use DropControl\Woo\Protocol\Admission;
use DropControl\Woo\Settlement\SettlementClient;
use DropControl\Woo\Storefront\Decision;
use DropControl\Woo\Storefront\DirectPurchase;
use DropControl\Woo\Verification\AdmissionVerifier;
use DropControl\Woo\Verification\VerificationResult;
use DropControl\Woo\WordPress\CartVerification;
use PHPUnit\Framework\TestCase;

final class PartnerClientTest extends TestCase
{
    private static string $origin = '';
    private static array $sim = [];

    public static function setUpBeforeClass(): void
    {
        $origin = getenv('DC_SIM_ORIGIN');
        if ($origin === false || $origin === '') {
            self::markTestSkipped('DC_SIM_ORIGIN not set; run scripts/test.sh');
        }
        if (@file_get_contents($origin . '/__sim/status') === false) {
            self::markTestSkipped('simulator not reachable at ' . $origin);
        }
        self::$origin = rtrim($origin, '/');
        $status = json_decode((string) file_get_contents(self::$origin . '/__sim/status'), true);
        self::$sim = $status['env'];
        $partnerOrigin = getenv('DC_SIM_PARTNER_ORIGIN');
        if (is_string($partnerOrigin) && $partnerOrigin !== '') {
            $partnerOrigin = rtrim($partnerOrigin, '/');
            self::$sim['DC_ADMIN_ORIGIN'] = $partnerOrigin;
            self::$sim['DC_SHOPPER_ORIGIN'] = $partnerOrigin;
        }
    }

    protected function setUp(): void
    {
        $this->setSimState(['outage' => false, 'phase' => 'live', 'items' => ['item:widget']]);
    }

    protected function tearDown(): void
    {
        $this->setSimState(['outage' => false, 'phase' => 'live', 'items' => ['item:widget']]);
    }

    public function testConfigPostures(): void
    {
        self::assertSame(ConfigOutcome::UNPAIRED, ConfigOutcome::load([])->status);

        $partial = ConfigOutcome::load(['DC_TENANT_ID' => 'partner:local-demo']);
        self::assertSame(ConfigOutcome::MISCONFIGURED, $partial->status);
        self::assertSame('missing', $partial->code);

        $badSlug = ConfigOutcome::load(['DC_TENANT_ID' => 'partner:Bad_Slug', 'DC_ROOT_SECRET' => str_repeat('A', 43)]);
        self::assertSame('bad_tenant', $badSlug->code);

        $badSecret = ConfigOutcome::load(['DC_TENANT_ID' => 'partner:local-demo', 'DC_ROOT_SECRET' => 'short']);
        self::assertSame('bad_secret', $badSecret->code);

        $paired = $this->config();
        self::assertTrue($paired->paired());
        self::assertSame('local-demo', $paired->config?->slug);
        self::assertStringStartsWith('dck1_', $paired->config?->adminCredential() ?? '');
    }

    public function testAccountHealthCheckAgainstSimulator(): void
    {
        $result = (new AccountClient($this->config()->config))->getAccount();

        self::assertTrue($result->ok, json_encode([$result->reason, $result->error]));
        self::assertSame('partner:local-demo', $result->account['tenantId']);
    }

    public function testAccountIsUnauthenticatedWithWrongSecret(): void
    {
        $config = ConfigOutcome::load([
            'DC_TENANT_ID' => 'partner:local-demo',
            'DC_ROOT_SECRET' => rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '='),
            'DC_ADMIN_ORIGIN' => self::$origin,
        ])->config;

        $result = (new AccountClient($config))->getAccount();

        self::assertFalse($result->ok);
        self::assertSame(AccountResult::UNAUTHENTICATED, $result->reason);
    }

    public function testProtectionReadyThenStaleRetainsVerifierAcrossOutage(): void
    {
        $service = new ProtectionService($this->config()->config);

        $ready = $service->read();
        self::assertSame(ProtectionSnapshot::READY, $ready->kind);
        self::assertArrayHasKey('item:widget', $ready->items);
        $publicKey = $ready->item('item:widget')['verification']['publicKey'];
        self::assertNotEmpty($publicKey);

        $this->setSimState(['outage' => true]);

        $stale = $service->read(true);
        self::assertSame(ProtectionSnapshot::STALE, $stale->kind);
        self::assertSame($ready->items, $stale->items, 'cached verifiers must survive an outage');
        self::assertSame($ready->fetchedAt, $stale->fetchedAt);
        self::assertSame('unavailable', $stale->reason);
    }

    public function testProtectionColdStartOutageIsUnavailable(): void
    {
        $this->setSimState(['outage' => true]);

        $service = new ProtectionService($this->config()->config);
        $snapshot = $service->read();

        self::assertSame(ProtectionSnapshot::UNAVAILABLE, $snapshot->kind);
        self::assertSame([], $snapshot->items);
    }

    public function testProtectionEndedDropHidesItem(): void
    {
        $service = new ProtectionService($this->config()->config);
        self::assertSame(ProtectionSnapshot::READY, $service->read()->kind);

        $this->setSimState(['phase' => 'ended']);

        $snapshot = $service->read(true);
        self::assertSame(ProtectionSnapshot::READY, $snapshot->kind);
        self::assertArrayNotHasKey('item:widget', $snapshot->items);
    }

    public function testSettlementConvertedThenReplay(): void
    {
        $minted = $this->mint('item:widget');
        $client = new SettlementClient($this->config()->config);

        $first = $client->settleOnce('converted-' . $minted['tokenId'], SettlementClient::CONVERTED, [$minted['token']]);
        self::assertTrue($first->ok, json_encode($first->reason));
        self::assertSame('converted', $first->tokens[0]['outcome']);

        $replay = $client->settleOnce('reconvert-' . $minted['tokenId'], SettlementClient::CONVERTED, [$minted['token']]);
        self::assertTrue($replay->ok);
        self::assertSame('replay', $replay->tokens[0]['outcome']);
    }

    public function testSettlementIsRetriedAcrossOutage(): void
    {
        $minted = $this->mint('item:widget');
        $client = new SettlementClient($this->config()->config);

        $this->setSimState(['outage' => true]);
        $duringOutage = $client->settleOnce('converted-' . $minted['tokenId'], SettlementClient::CONVERTED, [$minted['token']]);
        self::assertFalse($duringOutage->ok);
        self::assertTrue($duringOutage->retryable);

        $this->setSimState(['outage' => false]);
        $recovered = $client->settle('converted-' . $minted['tokenId'], SettlementClient::CONVERTED, [$minted['token']], 3, 10);
        self::assertTrue($recovered->ok);
        self::assertSame('converted', $recovered->tokens[0]['outcome']);
    }

    public function testProtectionFailsClosedOnMalformedItems(): void
    {
        $config = $this->config()->config;

        foreach (['{"ok":true,"items":["item:widget"]}', '{"ok":true,"items":[]}', '{"ok":true}', '{"items":{}}', 'not json'] as $body) {
            $transport = new class ($body) implements Transport {
                public function __construct(private readonly string $body)
                {
                }

                public function send(HttpRequest $request): HttpResponse
                {
                    return new HttpResponse(200, $this->body);
                }
            };

            $snapshot = (new ProtectionService($config, $transport, new InMemoryProtectionStore()))->read();

            self::assertSame(ProtectionSnapshot::UNAVAILABLE, $snapshot->kind, $body);
            self::assertSame([], $snapshot->items, $body);
        }
    }

    public function testProtectionReusesFreshCacheAndThrottlesFailuresAcrossInstances(): void
    {
        $config = $this->config()->config;
        $store = new InMemoryProtectionStore();
        $now = 1000;
        $clock = function () use (&$now): int {
            return $now;
        };
        $transport = new class ($store) implements Transport {
            public int $calls = 0;
            public bool $fail = false;

            public function __construct(private readonly InMemoryProtectionStore $store)
            {
            }

            public function send(HttpRequest $request): HttpResponse
            {
                $this->calls++;
                $state = $this->store->load();

                if ($state !== null && $state['kind'] === ProtectionSnapshot::READY && $this->fail) {
                    return new HttpResponse(503, '{"ok":false,"code":"unavailable"}');
                }

                return new HttpResponse(200, '{"ok":true,"version":1,"items":{"item:widget":{"drop":"dr_local_1","state":"live","entryUrl":"https://x/lobby/1","verification":{"alg":2,"publicKey":"k","items":{"item:widget":"item:widget"}}}}}');
            }
        };

        $service = fn (): ProtectionService => new ProtectionService($config, $transport, $store, $clock);

        self::assertSame(ProtectionSnapshot::READY, $service()->read()->kind);
        self::assertSame(1, $transport->calls);

        $now += 10;
        self::assertSame(ProtectionSnapshot::READY, $service()->read()->kind);
        self::assertSame(1, $transport->calls, 'fresh cache reused across instances within TTL');

        $now += 25;
        $transport->fail = true;
        $first = $service()->read();
        self::assertSame(ProtectionSnapshot::STALE, $first->kind);
        self::assertSame(2, $transport->calls);

        $now += 1;
        $service()->read();
        self::assertSame(2, $transport->calls, 'failure throttle suppresses a redundant pull across instances');

        $now += 2;
        $service()->read();
        self::assertSame(3, $transport->calls, 'pull resumes after the failure throttle window');
    }

    public function testDirectPurchaseTruthTable(): void
    {
        $unpaired = DirectPurchase::decide(ConfigOutcome::load([]), null, 'woo:product:10');
        self::assertTrue($unpaired->allowed);
        self::assertSame(Decision::UNPAIRED, $unpaired->reason);

        $misconfigured = DirectPurchase::decide(ConfigOutcome::load(['DC_TENANT_ID' => 'partner:local-demo']), null, 'woo:product:10');
        self::assertFalse($misconfigured->allowed);
        self::assertSame(Decision::MISCONFIGURED, $misconfigured->reason);

        $config = $this->config();

        $ready = new ProtectionSnapshot(ProtectionSnapshot::READY, ['woo:product:10' => ['drop' => 'dr_1', 'state' => 'live', 'entryUrl' => 'https://lobby/x', 'name' => 'Drop']]);

        $protected = DirectPurchase::decide($config, $ready, 'woo:product:10');
        self::assertFalse($protected->allowed);
        self::assertSame(Decision::PROTECTED, $protected->reason);
        self::assertSame('https://lobby/x', $protected->entryUrl);
        self::assertSame('live', $protected->state);

        $absent = DirectPurchase::decide($config, $ready, 'woo:product:11');
        self::assertTrue($absent->allowed);
        self::assertSame(Decision::UNPROTECTED, $absent->reason);

        $stale = new ProtectionSnapshot(ProtectionSnapshot::STALE, $ready->items, 1, 'unreachable');
        self::assertFalse(DirectPurchase::decide($config, $stale, 'woo:product:10')->allowed, 'stale keeps cached refs refused');
        $staleAbsent = DirectPurchase::decide($config, $stale, 'woo:product:11');
        self::assertFalse($staleAbsent->allowed);
        self::assertSame(Decision::UNAVAILABLE, $staleAbsent->reason);
        self::assertNull($staleAbsent->entryUrl);

        $cold = DirectPurchase::decide($config, new ProtectionSnapshot(ProtectionSnapshot::UNAVAILABLE, [], 0, 'unreachable'), 'woo:product:10');
        self::assertFalse($cold->allowed);
        self::assertSame(Decision::UNAVAILABLE, $cold->reason);
    }

    public function testDirectPurchaseRejectsNonHttpEntryUrl(): void
    {
        $config = $this->config();
        $snapshot = new ProtectionSnapshot(ProtectionSnapshot::READY, [
            'woo:product:10' => ['drop' => 'dr_1', 'state' => 'live', 'entryUrl' => 'javascript:alert(1)'],
        ]);

        $decision = DirectPurchase::decide($config, $snapshot, 'woo:product:10');
        self::assertSame(Decision::PROTECTED, $decision->reason);
        self::assertNull($decision->entryUrl);
    }

    public function testVerifierUsesCachedVerifierOfflineIncludingStaleWithoutPulling(): void
    {
        $minted = $this->mint('item:widget');
        $config = $this->config();
        $store = new InMemoryProtectionStore();
        $now = 1000;
        $clock = function () use (&$now): int {
            return $now;
        };

        $seedService = new ProtectionService($config->config, store: $store, clock: $clock);
        self::assertSame(ProtectionSnapshot::READY, $seedService->read()->kind);

        $calls = 0;
        $countingTransport = new class ($calls) implements Transport {
            public function __construct(private int &$calls)
            {
            }

            public function send(HttpRequest $request): HttpResponse
            {
                $this->calls++;

                return new HttpResponse(503, '{"ok":false,"code":"unavailable"}');
            }
        };

        $now += 3600;
        $offlineService = new ProtectionService($config->config, $countingTransport, $store, $clock);
        $verifier = new AdmissionVerifier($config, $offlineService);

        $verified = $verifier->verify($minted['token'], 'item:widget', 1);
        self::assertTrue($verified->ok, json_encode([$verified->reason, $verified->error]));
        self::assertSame($minted['tokenId'], $verified->admission['tokenId']);
        self::assertSame(0, $calls);

        $stale = $offlineService->read(true);
        self::assertSame(ProtectionSnapshot::STALE, $stale->kind);
        self::assertSame(1, $calls);

        $duringOutage = $verifier->verify($minted['token']);
        self::assertTrue($duringOutage->ok, 'cached stale verifier must fail open for admitted shoppers');
        self::assertSame(1, $calls);
    }

    public function testVerifierColdMissPullsOnceAndEnforcesChecks(): void
    {
        $minted = $this->mint('item:widget');
        $tampered = $this->post('/__sim/mint', ['itemRef' => 'item:widget', 'quantity' => 1, 'mode' => 'tampered']);
        $foreign = $this->post('/__sim/mint', ['itemRef' => 'item:widget', 'quantity' => 1, 'mode' => 'foreign']);
        $config = $this->config();

        $verifier = new AdmissionVerifier($config, new ProtectionService($config->config));

        $ok = $verifier->verify($minted['token']);
        self::assertTrue($ok->ok, json_encode([$ok->reason, $ok->error]));

        $badItem = $verifier->verify($minted['token'], 'item:other');
        self::assertFalse($badItem->ok);
        self::assertSame(VerificationResult::ITEM_MISMATCH, $badItem->reason);

        $badQty = $verifier->verify($minted['token'], 'item:widget', 2);
        self::assertFalse($badQty->ok);
        self::assertSame(VerificationResult::QUANTITY_MISMATCH, $badQty->reason);

        $badSig = $verifier->verify($tampered['token']);
        self::assertFalse($badSig->ok);
        self::assertSame(Admission::SIGNATURE_INVALID, $badSig->reason);

        $wrongTenant = $verifier->verify($foreign['token']);
        self::assertFalse($wrongTenant->ok);
        self::assertSame(VerificationResult::WRONG_TENANT, $wrongTenant->reason);

        $badFormat = $verifier->verify('dct9.abc.def');
        self::assertFalse($badFormat->ok);
        self::assertSame(Admission::UNSUPPORTED_FORMAT, $badFormat->reason);

        $unpaired = (new AdmissionVerifier(ConfigOutcome::load([]), null))->verify($minted['token']);
        self::assertFalse($unpaired->ok);
        self::assertSame(VerificationResult::UNPAIRED, $unpaired->reason);

        $misconfigured = (new AdmissionVerifier(ConfigOutcome::load(['DC_TENANT_ID' => 'partner:local-demo']), null))->verify($minted['token']);
        self::assertFalse($misconfigured->ok);
        self::assertSame(VerificationResult::MISCONFIGURED, $misconfigured->reason);
    }

    public function testVerifierDropNotFoundDistinguishesEndedFromColdOutage(): void
    {
        $minted = $this->mint('item:widget');
        $config = $this->config();

        $this->setSimState(['phase' => 'ended']);
        $endedVerifier = new AdmissionVerifier($config, new ProtectionService($config->config));
        $ended = $endedVerifier->verify($minted['token']);

        self::assertFalse($ended->ok);
        self::assertSame(VerificationResult::DROP_NOT_FOUND, $ended->reason);
        self::assertNull($ended->admission);
        self::assertTrue($ended->directBuyAllowed);
        self::assertSame('item:widget', $ended->unverifiedItemRef);
        self::assertSame(1, $ended->unverifiedQuantity);

        $this->setSimState(['phase' => 'live', 'outage' => true]);
        $outageVerifier = new AdmissionVerifier($config, new ProtectionService($config->config));
        $outage = $outageVerifier->verify($minted['token']);

        self::assertFalse($outage->ok);
        self::assertSame(VerificationResult::VERIFIER_UNAVAILABLE, $outage->reason);
        self::assertFalse($outage->directBuyAllowed);
    }

    public function testCheckoutRefusalReasonsMapToShopperFailures(): void
    {
        self::assertSame('quantity_locked', CartVerification::refusalReason(VerificationResult::QUANTITY_MISMATCH));
        self::assertSame('drop_ended', CartVerification::refusalReason(VerificationResult::DROP_NOT_FOUND));
        self::assertSame('verification_unavailable', CartVerification::refusalReason(VerificationResult::VERIFIER_UNAVAILABLE));
        self::assertSame('admission_invalid', CartVerification::refusalReason(Admission::SIGNATURE_INVALID));

        $refused = CartVerification::refused('protected_in_cart', 'nope');
        self::assertFalse($refused->allowed);
        self::assertSame([], $refused->claims);

        $allowed = CartVerification::allowed([['tokenId' => 'tok_1']]);
        self::assertTrue($allowed->allowed);
        self::assertSame('tok_1', $allowed->claims[0]['tokenId']);
    }

    private function config(): ConfigOutcome
    {
        return ConfigOutcome::load(self::$sim);
    }

    /**
     * @return array<string, mixed>
     */
    private function mint(string $itemRef): array
    {
        return $this->post('/__sim/mint', ['itemRef' => $itemRef, 'quantity' => 1]);
    }

    /**
     * @param array<string, mixed> $body
     */
    private function setSimState(array $body): void
    {
        $this->post('/__sim/state', $body);
    }

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    private function post(string $path, array $body): array
    {
        $context = stream_context_create([
            'http' => [
                'method' => 'POST',
                'header' => "Content-Type: application/json\r\n",
                'content' => json_encode($body),
                'timeout' => 5,
            ],
        ]);

        return json_decode((string) file_get_contents(self::$origin . $path, false, $context), true);
    }
}
