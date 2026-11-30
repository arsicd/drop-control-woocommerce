<?php

declare(strict_types=1);

namespace DropControl\Woo\Protocol;

final class Admission
{
    public const MALFORMED = 'malformed';
    public const UNSUPPORTED_FORMAT = 'unsupported_format';
    public const UNSUPPORTED_VERSION = 'unsupported_version';
    public const PURPOSE_MISMATCH = 'purpose_mismatch';
    public const ALG_MISMATCH = 'alg_mismatch';
    public const FIELD_OUT_OF_RANGE = 'field_out_of_range';
    public const SIGNATURE_INVALID = 'signature_invalid';

    private const TAG = 'dct1';
    private const VERSION = 1;
    private const PURPOSE_TOKEN = 1;
    private const ALG_ED25519 = 2;

    private const MAX_TENANT_BYTES = 128;
    private const MAX_DROP_BYTES = 128;
    private const MAX_ITEM_REF_BYTES = 128;
    private const MAX_TOKEN_ID_BYTES = 64;
    private const MAX_BUYER_ID_BYTES = 64;
    private const MAX_QUANTITY = 1_000_000;
    private const SIGNATURE_BYTES = 64;

    private const ED25519_SPKI_PREFIX = "\x30\x2a\x30\x05\x06\x03\x2b\x65\x70\x03\x21\x00";

    /**
     * @return array{tenant:string, drop:string, itemRef:string, quantity:int, tokenId:string, issuedAt:int, buyerId:?string}|null
     */
    public static function decodeUnverified(string $wire): ?array
    {
        $unframed = self::unframe($wire);

        if (isset($unframed['reason'])) {
            return null;
        }

        $decoded = self::decodeFields($unframed['payload']);

        return isset($decoded['fields']) ? $decoded['fields'] : null;
    }

    /**
     * @return array{ok:true, fields:array{tenant:string, drop:string, itemRef:string, quantity:int, tokenId:string, issuedAt:int, buyerId:?string}}|array{ok:false, reason:string}
     */
    public static function verify(string $wire, string $publicKey): array
    {
        $unframed = self::unframe($wire);

        if (isset($unframed['reason'])) {
            return ['ok' => false, 'reason' => $unframed['reason']];
        }

        $decoded = self::decodeFields($unframed['payload']);

        if (!isset($decoded['fields'])) {
            return ['ok' => false, 'reason' => $decoded['reason']];
        }

        if (strlen($unframed['signature']) !== self::SIGNATURE_BYTES) {
            return ['ok' => false, 'reason' => self::MALFORMED];
        }

        if (!self::verifySignature($unframed['payload'], $unframed['signature'], $publicKey)) {
            return ['ok' => false, 'reason' => self::SIGNATURE_INVALID];
        }

        return ['ok' => true, 'fields' => $decoded['fields']];
    }

    /**
     * @return array{payload:string, signature:string}|array{reason:string}
     */
    private static function unframe(string $wire): array
    {
        $parts = explode('.', $wire);

        if (count($parts) !== 3) {
            return ['reason' => self::MALFORMED];
        }

        if ($parts[0] !== self::TAG) {
            return ['reason' => self::UNSUPPORTED_FORMAT];
        }

        $payload = Base64Url::decode($parts[1]);
        $signature = Base64Url::decode($parts[2]);

        if ($payload === null || $signature === null) {
            return ['reason' => self::MALFORMED];
        }

        return ['payload' => $payload, 'signature' => $signature];
    }

    /**
     * @return array{fields:array{tenant:string, drop:string, itemRef:string, quantity:int, tokenId:string, issuedAt:int, buyerId:?string}}|array{reason:string}
     */
    private static function decodeFields(string $payload): array
    {
        $length = strlen($payload);

        if ($length < 3) {
            return ['reason' => self::MALFORMED];
        }

        if (ord($payload[0]) !== self::VERSION) {
            return ['reason' => self::UNSUPPORTED_VERSION];
        }

        if (ord($payload[1]) !== self::PURPOSE_TOKEN) {
            return ['reason' => self::PURPOSE_MISMATCH];
        }

        if (ord($payload[2]) !== self::ALG_ED25519) {
            return ['reason' => self::ALG_MISMATCH];
        }

        $offset = 3;

        $tenant = self::readString($payload, $offset, self::MAX_TENANT_BYTES);
        if (isset($tenant['reason'])) {
            return $tenant;
        }

        $drop = self::readString($payload, $offset, self::MAX_DROP_BYTES);
        if (isset($drop['reason'])) {
            return $drop;
        }

        $itemRef = self::readString($payload, $offset, self::MAX_ITEM_REF_BYTES);
        if (isset($itemRef['reason'])) {
            return $itemRef;
        }

        $quantity = self::readU32($payload, $offset);
        if ($quantity === null) {
            return ['reason' => self::MALFORMED];
        }

        $tokenId = self::readString($payload, $offset, self::MAX_TOKEN_ID_BYTES);
        if (isset($tokenId['reason'])) {
            return $tokenId;
        }

        $issuedAt = self::readU32($payload, $offset);
        if ($issuedAt === null) {
            return ['reason' => self::MALFORMED];
        }

        if ($offset + 1 > $length) {
            return ['reason' => self::MALFORMED];
        }

        $present = ord($payload[$offset]);
        $offset += 1;

        $buyerId = null;

        if ($present === 1) {
            $buyer = self::readString($payload, $offset, self::MAX_BUYER_ID_BYTES);
            if (isset($buyer['reason'])) {
                return $buyer;
            }
            $buyerId = $buyer['value'];
        } elseif ($present !== 0) {
            return ['reason' => self::MALFORMED];
        }

        if ($offset !== $length) {
            return ['reason' => self::MALFORMED];
        }

        if ($quantity < 1 || $quantity > self::MAX_QUANTITY) {
            return ['reason' => self::FIELD_OUT_OF_RANGE];
        }

        return [
            'fields' => [
                'tenant' => $tenant['value'],
                'drop' => $drop['value'],
                'itemRef' => $itemRef['value'],
                'quantity' => $quantity,
                'tokenId' => $tokenId['value'],
                'issuedAt' => $issuedAt,
                'buyerId' => $buyerId,
            ],
        ];
    }

    /**
     * @return array{value:string}|array{reason:string}
     */
    private static function readString(string $payload, int &$offset, int $maxBytes): array
    {
        if ($offset + 2 > strlen($payload)) {
            return ['reason' => self::MALFORMED];
        }

        $length = (ord($payload[$offset]) << 8) | ord($payload[$offset + 1]);
        $offset += 2;

        if ($length === 0 || $length > $maxBytes) {
            return ['reason' => self::FIELD_OUT_OF_RANGE];
        }

        if ($offset + $length > strlen($payload)) {
            return ['reason' => self::MALFORMED];
        }

        $slice = substr($payload, $offset, $length);
        $offset += $length;

        $value = self::fatalUtf8($slice);

        if ($value === null) {
            return ['reason' => self::MALFORMED];
        }

        return ['value' => $value];
    }

    private static function readU32(string $payload, int &$offset): ?int
    {
        if ($offset + 4 > strlen($payload)) {
            return null;
        }

        $value = unpack('N', substr($payload, $offset, 4))[1];
        $offset += 4;

        return $value;
    }

    private static function fatalUtf8(string $bytes): ?string
    {
        if (preg_match('//u', $bytes) !== 1) {
            return null;
        }

        return $bytes;
    }

    private static function verifySignature(string $payload, string $signature, string $publicKey): bool
    {
        $spki = Base64Url::decode($publicKey);

        if ($spki === null || strlen($spki) !== 44) {
            return false;
        }

        if (substr($spki, 0, 12) !== self::ED25519_SPKI_PREFIX) {
            return false;
        }

        $rawKey = substr($spki, 12, 32);

        if (!function_exists('sodium_crypto_sign_verify_detached')) {
            return false;
        }

        return sodium_crypto_sign_verify_detached($signature, $payload, $rawKey);
    }
}
