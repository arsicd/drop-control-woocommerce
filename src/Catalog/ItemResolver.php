<?php

declare(strict_types=1);

namespace DropControl\Woo\Catalog;

final class ItemResolver
{
    public function resolve(string $itemRef): ?array
    {
        $parsed = ItemRef::variation($itemRef);

        if ($parsed !== null) {
            $parent = wc_get_product($parsed['productId']);
            $variation = wc_get_product($parsed['variationId']);

            if (
                $parent instanceof \WC_Product
                && $parent->is_type('variable')
                && $parent->get_status() === 'publish'
                && $variation instanceof \WC_Product_Variation
                && $variation->get_parent_id() === $parsed['productId']
                && $variation->get_status() === 'publish'
            ) {
                return [
                    'productId' => $parsed['productId'],
                    'variationId' => $parsed['variationId'],
                    'attributes' => $variation->get_variation_attributes(),
                    'product' => $variation,
                ];
            }

            return null;
        }

        $parsed = ItemRef::product($itemRef);

        if ($parsed !== null) {
            $product = wc_get_product($parsed['productId']);

            if (
                $product instanceof \WC_Product
                && $product->is_type('simple')
                && $product->get_status() === 'publish'
            ) {
                return [
                    'productId' => $parsed['productId'],
                    'variationId' => 0,
                    'attributes' => [],
                    'product' => $product,
                ];
            }
        }

        return null;
    }

    public function resolves(string $itemRef): bool
    {
        return $this->resolve($itemRef) !== null;
    }

    /**
     * @param list<string> $itemRefs
     * @return list<string>
     */
    public function unresolved(array $itemRefs): array
    {
        $missing = [];

        foreach ($itemRefs as $itemRef) {
            if (!$this->resolves($itemRef)) {
                $missing[] = $itemRef;
            }
        }

        return $missing;
    }
}
