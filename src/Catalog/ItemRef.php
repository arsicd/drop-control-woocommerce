<?php

declare(strict_types=1);

namespace DropControl\Woo\Catalog;

final class ItemRef
{
    public const PRODUCT_PREFIX = 'woo:product:';
    public const VARIATION_PREFIX = 'woo:variation:';
    public const FORBIDDEN_PREFIX = 'variant:';
    public const MAX_BYTES = 128;

    public static function forProduct(int $productId): string
    {
        return self::PRODUCT_PREFIX . $productId;
    }

    public static function forVariation(int $parentId, int $variationId): string
    {
        return self::VARIATION_PREFIX . $parentId . ':' . $variationId;
    }

    /**
     * @return array{productId:int, variationId:0}|null
     */
    public static function product(string $itemRef): ?array
    {
        if (strlen($itemRef) > self::MAX_BYTES || !str_starts_with($itemRef, self::PRODUCT_PREFIX)) {
            return null;
        }

        $id = substr($itemRef, strlen(self::PRODUCT_PREFIX));

        if (!self::positiveInt($id)) {
            return null;
        }

        return ['productId' => (int) $id, 'variationId' => 0];
    }

    /**
     * @return array{productId:int, variationId:int}|null
     */
    public static function variation(string $itemRef): ?array
    {
        if (strlen($itemRef) > self::MAX_BYTES || !str_starts_with($itemRef, self::VARIATION_PREFIX)) {
            return null;
        }

        $rest = substr($itemRef, strlen(self::VARIATION_PREFIX));
        $parts = explode(':', $rest);

        if (count($parts) !== 2 || !self::positiveInt($parts[0]) || !self::positiveInt($parts[1])) {
            return null;
        }

        return ['productId' => (int) $parts[0], 'variationId' => (int) $parts[1]];
    }

    public static function wellFormed(string $itemRef): bool
    {
        return self::resolve($itemRef) !== null;
    }

    /**
     * @return array{productId:int, variationId:int}|null
     */
    public static function resolve(string $itemRef): ?array
    {
        if ($itemRef === '' || strlen($itemRef) > self::MAX_BYTES || str_starts_with($itemRef, self::FORBIDDEN_PREFIX)) {
            return null;
        }

        return self::variation($itemRef) ?? self::product($itemRef);
    }

    private static function positiveInt(string $value): bool
    {
        return $value !== ''
            && ctype_digit($value)
            && (int) $value > 0
            && (string) (int) $value === $value;
    }
}
