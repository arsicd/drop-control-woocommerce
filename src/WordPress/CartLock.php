<?php

declare(strict_types=1);

namespace DropControl\Woo\WordPress;

final class CartLock
{
    public static function register(): void
    {
        add_filter('woocommerce_store_api_product_quantity_editable', [self::class, 'storeApiEditable'], 10, 3);
        add_filter('woocommerce_store_api_product_quantity_minimum', [self::class, 'storeApiMinimum'], 10, 3);
        add_filter('woocommerce_store_api_product_quantity_maximum', [self::class, 'storeApiMaximum'], 10, 3);
        add_filter('woocommerce_store_api_cart_item_quantity_validation', [self::class, 'storeApiValidateQuantity'], 10, 4);

        add_filter('woocommerce_cart_item_quantity', [self::class, 'classicQuantity'], 10, 3);
        add_filter('woocommerce_update_cart_validation', [self::class, 'classicUpdateValidation'], 10, 4);
    }

    public static function admittedQuantity(?array $cartItem): ?int
    {
        if (!is_array($cartItem)) {
            return null;
        }

        $admission = $cartItem[Handoff::CART_ADMISSION_KEY] ?? null;

        if (!is_array($admission)) {
            return null;
        }

        $quantity = (int) ($admission['quantity'] ?? 0);

        return $quantity > 0 ? $quantity : null;
    }

    public static function storeApiEditable(mixed $editable, \WC_Product $product, ?array $cartItem = null): mixed
    {
        return self::admittedQuantity($cartItem) === null ? $editable : false;
    }

    public static function storeApiMinimum(mixed $minimum, \WC_Product $product, ?array $cartItem = null): mixed
    {
        return self::admittedQuantity($cartItem) ?? $minimum;
    }

    public static function storeApiMaximum(mixed $maximum, \WC_Product $product, ?array $cartItem = null): mixed
    {
        return self::admittedQuantity($cartItem) ?? $maximum;
    }

    public static function storeApiValidateQuantity(mixed $valid, mixed $quantity, \WC_Product $product, array $cartItem): mixed
    {
        $admitted = self::admittedQuantity($cartItem);

        if ($admitted === null || (int) wc_stock_amount($quantity) === $admitted) {
            return $valid;
        }

        return new \WP_Error('dc_woo_quantity_locked', self::lockedMessage($product));
    }

    public static function classicQuantity(mixed $html, string $cartItemKey, array $cartItem): string
    {
        $admitted = self::admittedQuantity($cartItem);

        if ($admitted === null) {
            return is_string($html) ? $html : '';
        }

        return '<span class="dc-woo-locked-qty">' . esc_html((string) $admitted) . '</span>';
    }

    public static function classicUpdateValidation(mixed $passed, string $cartItemKey, array $values, mixed $quantity): bool
    {
        if ($passed !== true) {
            return false;
        }

        $admitted = self::admittedQuantity($values);

        if ($admitted === null || (int) wc_stock_amount($quantity) === $admitted) {
            return true;
        }

        $product = $values['data'] ?? null;

        wc_add_notice(
            $product instanceof \WC_Product
                ? self::lockedMessage($product)
                : __('The quantity of a drop item in your cart is locked to the quantity you claimed.', 'drop-control-woocommerce'),
            'error',
        );

        return false;
    }

    private static function lockedMessage(\WC_Product $product): string
    {
        return sprintf(
            __('The quantity of "%s" is locked to the quantity you claimed in the drop. Remove it from your cart to change your order.', 'drop-control-woocommerce'),
            $product->get_name(),
        );
    }
}
