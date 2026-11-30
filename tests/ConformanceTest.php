<?php

declare(strict_types=1);

namespace DropControl\Woo\Tests;

use DropControl\Woo\Protocol\Admission;
use DropControl\Woo\Protocol\Base64Url;
use DropControl\Woo\Protocol\PurposeKey;
use PHPUnit\Framework\TestCase;

final class ConformanceTest extends TestCase
{
    /**
     * @return array<string, mixed>
     */
    private static function suite(): array
    {
        static $suite = null;
        if ($suite === null) {
            $path = getenv('DC_CONFORMANCE_PATH')
                ?: dirname(__DIR__, 2) . '/partner-sdk/spec/conformance.json';
            $suite = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        }
        return $suite;
    }

    /**
     * @return iterable<string, array{0:string, 1:string}>
     */
    public static function validBase64UrlCases(): iterable
    {
        foreach (self::suite()['base64url']['valid'] as $case) {
            yield $case['name'] => [$case['encoded'], $case['hex']];
        }
    }

    /**
     * @dataProvider validBase64UrlCases
     */
    public function testDecodesValidBase64Url(string $encoded, string $hex): void
    {
        $decoded = Base64Url::decode($encoded);

        self::assertNotNull($decoded, 'expected decode to succeed');
        self::assertSame($hex, bin2hex($decoded));
    }

    /**
     * @dataProvider validBase64UrlCases
     */
    public function testEncodesValidBase64Url(string $encoded, string $hex): void
    {
        self::assertSame($encoded, Base64Url::encode((string) hex2bin($hex)));
    }

    /**
     * @return iterable<string, array{0:string}>
     */
    public static function invalidBase64UrlCases(): iterable
    {
        foreach (self::suite()['base64url']['invalid'] as $case) {
            yield $case['name'] => [$case['encoded']];
        }
    }

    /**
     * @dataProvider invalidBase64UrlCases
     */
    public function testRejectsInvalidBase64Url(string $encoded): void
    {
        self::assertNull(Base64Url::decode($encoded));
    }

    /**
     * @return iterable<string, array{0:string}>
     */
    public static function trailingWhitespaceCases(): iterable
    {
        yield 'trailing newline' => ["--9\n"];
        yield 'trailing carriage return' => ["--9\r"];
        yield 'trailing space' => ['--9 '];
        yield 'trailing tab' => ["--9\t"];
        yield 'newline on valid encoding' => ["ABCD\n"];
    }

    /**
     * @dataProvider trailingWhitespaceCases
     */
    public function testRejectsTrailingWhitespace(string $encoded): void
    {
        self::assertNull(Base64Url::decode($encoded));
    }

    /**
     * @return iterable<string, array{0:string, 1:string}>
     */
    public static function validCredentials(): iterable
    {
        foreach (self::suite()['credentials']['valid'] as $case) {
            yield $case['name'] => [$case['rootSecret'], $case['expected'], $case['purpose'], $case['tenantId']];
        }
    }

    /**
     * @dataProvider validCredentials
     */
    public function testDerivesExpectedCredential(string $rootWire, string $expected, string $purpose, string $tenantId): void
    {
        $root = PurposeKey::rootSecretFromWire($rootWire);

        self::assertNotNull($root);
        self::assertSame($expected, PurposeKey::derive($root, $purpose, $tenantId));
    }

    /**
     * @return iterable<string, array{0:string}>
     */
    public static function invalidRootSecrets(): iterable
    {
        foreach (self::suite()['credentials']['invalidRootSecrets'] as $case) {
            yield $case['name'] => [$case['rootSecret']];
        }
    }

    /**
     * @dataProvider invalidRootSecrets
     */
    public function testRejectsInvalidRootSecret(string $value): void
    {
        self::assertNull(PurposeKey::rootSecretFromWire($value));
    }

    /**
     * @return iterable<string, array{0:string, 1:string, 2:array<string, mixed>}>
     */
    public static function verifyCases(): iterable
    {
        $default = self::suite()['admission']['defaultPublicKey'];
        foreach (self::suite()['admission']['verifyCases'] as $case) {
            yield $case['name'] => [$case['token'], $case['publicKey'] ?? $default, $case['expect']];
        }
    }

    /**
     * @dataProvider verifyCases
     * @param array<string, mixed> $expect
     */
    public function testMatchesVerifyVector(string $token, string $publicKey, array $expect): void
    {
        $result = Admission::verify($token, $publicKey);

        if ($expect['ok'] === true) {
            self::assertTrue($result['ok'], 'expected ok, got ' . json_encode($result));
            self::assertSame($expect['fields'], $result['fields']);
            return;
        }

        self::assertFalse($result['ok']);
        self::assertSame($expect['reason'], $result['reason']);
    }

    /**
     * @return iterable<string, array{0:string, 1:array<string, mixed>|null}>
     */
    public static function decodeUnverifiedCases(): iterable
    {
        foreach (self::suite()['admission']['decodeUnverifiedCases'] as $case) {
            yield $case['name'] => [$case['token'], $case['expect']];
        }
    }

    /**
     * @dataProvider decodeUnverifiedCases
     * @param array<string, mixed>|null $expect
     */
    public function testMatchesDecodeUnverifiedVector(string $token, ?array $expect): void
    {
        self::assertSame($expect, Admission::decodeUnverified($token));
    }
}
