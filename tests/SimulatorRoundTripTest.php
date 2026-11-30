<?php

declare(strict_types=1);

namespace DropControl\Woo\Tests;

use DropControl\Woo\Protocol\Admission;
use PHPUnit\Framework\TestCase;

final class SimulatorRoundTripTest extends TestCase
{
    private string $origin;

    public static function setUpBeforeClass(): void
    {
        $origin = getenv('DC_SIM_ORIGIN');
        if ($origin === false || $origin === '') {
            self::markTestSkipped('DC_SIM_ORIGIN not set; run scripts/test.sh');
        }
        if (@file_get_contents($origin . '/__sim/status') === false) {
            self::markTestSkipped('simulator not reachable at ' . $origin);
        }
    }

    protected function setUp(): void
    {
        $this->origin = rtrim((string) getenv('DC_SIM_ORIGIN'), '/');
    }

    public function testVerifiesTokenMintedByRealSigner(): void
    {
        $minted = $this->post('/__sim/mint', ['itemRef' => 'item:widget', 'quantity' => 3]);

        self::assertTrue($minted['ok']);
        self::assertSame('item:widget', $minted['fields']['itemRef']);
        self::assertSame(3, $minted['fields']['quantity']);

        $pull = $this->pull('local-demo');
        $publicKey = $pull['items']['item:widget']['verification']['publicKey'];

        $result = Admission::verify($minted['token'], $publicKey);

        self::assertTrue($result['ok'], 'expected ok, got ' . json_encode($result));
        self::assertSame($minted['fields'], $result['fields']);
        self::assertSame($minted['tokenId'], $result['fields']['tokenId']);
    }

    public function testRefusesTamperedSignature(): void
    {
        $minted = $this->post('/__sim/mint', ['itemRef' => 'item:widget', 'quantity' => 1]);

        $pull = $this->pull('local-demo');
        $publicKey = $pull['items']['item:widget']['verification']['publicKey'];

        $token = $minted['token'];
        $lastDot = (int) strrpos($token, '.');
        $tail = substr($token, $lastDot + 1);
        $altered = substr($token, 0, $lastDot + 1)
            . ($tail[0] === 'A' ? 'B' : 'A') . substr($tail, 1);

        $result = Admission::verify($altered, $publicKey);

        self::assertFalse($result['ok']);
        self::assertSame(Admission::SIGNATURE_INVALID, $result['reason']);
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

        return json_decode((string) file_get_contents($this->origin . $path, false, $context), true);
    }

    /**
     * @return array<string, mixed>
     */
    private function pull(string $slug): array
    {
        return json_decode((string) file_get_contents($this->origin . '/partner/' . $slug . '/protection'), true);
    }
}
