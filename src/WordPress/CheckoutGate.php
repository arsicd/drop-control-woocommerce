<?php

declare(strict_types=1);

namespace DropControl\Woo\WordPress;

use Automattic\WooCommerce\StoreApi\Exceptions\RouteException;
use DropControl\Woo\Config\ConfigOutcome;

final class CheckoutGate
{
    public const ITEM_TOKEN_ID = '_dc_token_id';
    public const ITEM_DROP_ID = '_dc_drop_id';
    public const ITEM_ITEM_REF = '_dc_item_ref';

    private static bool $registered = false;

    private static ?CartLineValidator $validator = null;

    public static function register(): void
    {
        if (self::$registered) {
            return;
        }

        self::$registered = true;

        add_action('woocommerce_after_checkout_validation', [self::class, 'validateClassicCheckout'], 10, 2);
        add_action('woocommerce_checkout_order_created', [self::class, 'claimOnOrderCreated']);
        add_action('woocommerce_checkout_create_order_line_item', [self::class, 'transferOrderLineItemMeta'], 10, 4);

        add_action('woocommerce_store_api_checkout_update_order_from_request', [self::class, 'validateStoreApiCheckout'], 10, 2);

        add_action('woocommerce_before_pay_action', [self::class, 'validatePayForOrder']);

        add_filter('woocommerce_hidden_order_itemmeta', [self::class, 'hideOrderItemMeta']);

        add_action('woocommerce_checkout_order_exception', [self::class, 'cleanupDraftOrder']);
    }

    public static function validateClassicCheckout(array $data, \WP_Error $errors): void
    {
        $cart = self::cart();

        if ($cart === null) {
            return;
        }

        $currentOrderId = WC()->session !== null ? absint(WC()->session->get('order_awaiting_payment')) : 0;
        $result = self::validator()->validate($cart, $currentOrderId > 0 ? $currentOrderId : null);

        if (!$result->allowed) {
            $errors->add('dc_woo_' . (string) $result->reason, (string) $result->message);
        }
    }

    public static function claimOnOrderCreated(\WC_Order $order): void
    {
        $cart = self::cart();

        if ($cart === null) {
            return;
        }

        $result = self::validator()->validate($cart, $order->get_id());

        if (!$result->allowed) {
            throw new \Exception((string) $result->message);
        }

        if ($result->claims === []) {
            return;
        }

        $claim = AdmissionStore::claimOrder($order->get_id(), $result->claims);

        if (!$claim->ok) {
            throw new \Exception(self::claimMessage($claim));
        }
    }

    public static function validateStoreApiCheckout(\WC_Order $order, \WP_REST_Request $request): void
    {
        if (strtoupper((string) $request->get_method()) !== 'POST') {
            return;
        }

        $cart = self::cart();

        if ($cart === null) {
            return;
        }

        $result = self::validator()->validate($cart, $order->get_id());

        if (!$result->allowed) {
            throw new RouteException('dc_woo_' . (string) $result->reason, (string) $result->message, 409);
        }

        if ($result->claims === []) {
            return;
        }

        $claim = AdmissionStore::claimOrder($order->get_id(), $result->claims);

        if (!$claim->ok) {
            throw new RouteException('dc_woo_' . (string) $claim->reason, self::claimMessage($claim), 409);
        }
    }

    public static function transferOrderLineItemMeta(\WC_Order_Item_Product $item, string $cartItemKey, array $values, \WC_Order $order): void
    {
        $verified = self::verifiedAdmissionFor($values);

        if ($verified === null || Options::config()->status === ConfigOutcome::UNPAIRED) {
            $item->delete_meta_data(self::ITEM_TOKEN_ID);
            $item->delete_meta_data(self::ITEM_DROP_ID);
            $item->delete_meta_data(self::ITEM_ITEM_REF);

            return;
        }

        $item->update_meta_data(self::ITEM_TOKEN_ID, (string) $verified['tokenId']);
        $item->update_meta_data(self::ITEM_DROP_ID, (string) $verified['drop']);
        $item->update_meta_data(self::ITEM_ITEM_REF, (string) $verified['itemRef']);
    }

    public static function hideOrderItemMeta(mixed $keys): array
    {
        $keys = is_array($keys) ? $keys : [];
        $keys[] = self::ITEM_TOKEN_ID;
        $keys[] = self::ITEM_DROP_ID;
        $keys[] = self::ITEM_ITEM_REF;

        return array_values(array_unique($keys));
    }

    public static function validatePayForOrder(\WC_Order $order): void
    {
        foreach ($order->get_items() as $item) {
            if (!$item instanceof \WC_Order_Item_Product) {
                continue;
            }

            $tokenId = $item->get_meta(self::ITEM_TOKEN_ID);

            if (!is_string($tokenId) || $tokenId === '') {
                continue;
            }

            if (self::ownsRedeemedRow($tokenId, $order->get_id())) {
                continue;
            }

            wc_add_notice(
                __('This order can no longer be paid because its drop admission has already been used. Please return to the drop lobby and claim the item again.', 'drop-control-woocommerce'),
                'error',
            );

            return;
        }
    }

    public static function cleanupDraftOrder(\WC_Order $order): void
    {
        $owned = false;
        $tokenIds = [];

        foreach ($order->get_items() as $item) {
            if (!$item instanceof \WC_Order_Item_Product) {
                continue;
            }

            $tokenId = $item->get_meta(self::ITEM_TOKEN_ID);

            if (is_string($tokenId) && $tokenId !== '') {
                $tokenIds[] = $tokenId;
            }
        }

        if ($tokenIds === []) {
            return;
        }

        global $wpdb;

        $table = AdmissionStore::tableName();

        foreach ($tokenIds as $tokenId) {
            $row = AdmissionStore::find($tokenId);

            if ($row !== null && (string) $row['state'] === AdmissionStore::STATE_REDEEMED && $row['order_id'] === $order->get_id()) {
                $owned = true;

                break;
            }
        }

        if (!$owned) {
            return;
        }

        foreach ($tokenIds as $tokenId) {
            $wpdb->delete($table, ['token_id' => $tokenId, 'order_id' => $order->get_id(), 'state' => AdmissionStore::STATE_REDEEMED]);
        }
    }

    private static function ownsRedeemedRow(string $tokenId, int $orderId): bool
    {
        $row = AdmissionStore::find($tokenId);

        if ($row === null || (string) $row['state'] !== AdmissionStore::STATE_REDEEMED) {
            return false;
        }

        return $row['order_id'] === $orderId;
    }

    private static function verifiedAdmissionFor(array $values): ?array
    {
        $admission = $values[Handoff::CART_ADMISSION_KEY] ?? null;

        if (!is_array($admission)) {
            return null;
        }

        $token = is_string($admission['token'] ?? null) ? $admission['token'] : '';
        $itemRef = is_string($admission['itemRef'] ?? null) ? $admission['itemRef'] : '';
        $quantity = (int) ($values['quantity'] ?? 0);

        if ($token === '' || $itemRef === '' || $quantity <= 0) {
            return null;
        }

        $result = (new \DropControl\Woo\Verification\AdmissionVerifier(Options::config(), Options::service()))
            ->verify($token, $itemRef, $quantity);

        return $result->ok && is_array($result->admission) ? $result->admission : null;
    }

    private static function claimMessage(ClaimResult $result): string
    {
        return match ($result->reason) {
            ClaimResult::RELEASED => __('This drop admission has already been used and can no longer be redeemed. Please return to the drop lobby.', 'drop-control-woocommerce'),
            ClaimResult::CONFLICT => __('This drop admission is already being used by another order. Please return to the drop lobby.', 'drop-control-woocommerce'),
            ClaimResult::DUPLICATE => __('The same drop admission appears on more than one cart line. Remove the extra line to continue.', 'drop-control-woocommerce'),
            default => __('We could not reserve your drop admission right now. Please try again.', 'drop-control-woocommerce'),
        };
    }

    private static function cart(): ?\WC_Cart
    {
        if (!function_exists('WC')) {
            return null;
        }

        if (WC()->cart === null && function_exists('wc_load_cart')) {
            wc_load_cart();
        }

        return WC()->cart;
    }

    private static function validator(): CartLineValidator
    {
        return self::$validator ??= new CartLineValidator();
    }
}
