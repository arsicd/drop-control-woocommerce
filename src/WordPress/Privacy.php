<?php

declare(strict_types=1);

namespace DropControl\Woo\WordPress;

final class Privacy
{
    public const EXPORTER_KEY = 'drop-control-admissions';
    public const ERASER_KEY = 'drop-control-admissions';
    public const GROUP_ID = 'drop-control-admissions';
    public const PAGE_SIZE = 50;

    private const ACTIVE_ORDER_STATUSES = ['pending', 'on-hold', 'processing'];

    private static bool $registered = false;

    public static function register(): void
    {
        if (self::$registered) {
            return;
        }

        self::$registered = true;

        add_filter('wp_privacy_personal_data_exporters', [self::class, 'registerExporter']);
        add_filter('wp_privacy_personal_data_erasers', [self::class, 'registerEraser'], 5);
        add_action('woocommerce_privacy_remove_order_personal_data', [self::class, 'eraseOrder']);
    }

    public static function registerExporter(array $exporters): array
    {
        $exporters[self::EXPORTER_KEY] = [
            'exporter_friendly_name' => __('Drop Control admission records', 'drop-control-woocommerce'),
            'callback' => [self::class, 'export'],
        ];

        return $exporters;
    }

    public static function registerEraser(array $erasers): array
    {
        $erasers[self::ERASER_KEY] = [
            'eraser_friendly_name' => __('Drop Control admission records', 'drop-control-woocommerce'),
            'callback' => [self::class, 'erase'],
        ];

        return $erasers;
    }

    public static function export(string $emailAddress, int $page = 1): array
    {
        $result = self::admissionRowsForEmail($emailAddress, max(1, $page));
        $items = [];

        foreach ($result['rows'] as $row) {
            $items[] = [
                'group_id' => self::GROUP_ID,
                'group_label' => __('Drop Control admissions', 'drop-control-woocommerce'),
                'item_id' => 'dc-admission-' . (string) $row['token_id'],
                'data' => self::exportFields($row),
            ];
        }

        return ['data' => $items, 'done' => !$result['hasMore']];
    }

    public static function erase(string $emailAddress, int $page = 1): array
    {
        $response = [
            'items_removed' => false,
            'items_retained' => false,
            'messages' => [],
            'done' => true,
        ];

        $result = self::admissionRowsForEmail($emailAddress, max(1, $page));

        foreach ($result['rows'] as $row) {
            if (!self::eraseRow($row)) {
                $response['items_retained'] = true;
                $response['messages'][] = sprintf(
                    __('Retained Drop Control admission for order %s while its drop settlement is still outstanding.', 'drop-control-woocommerce'),
                    (string) $row['order_id'],
                );

                continue;
            }

            $response['items_removed'] = true;
            $response['messages'][] = sprintf(
                __('Scrubbed the Drop Control admission linked to order %s.', 'drop-control-woocommerce'),
                (string) $row['order_id'],
            );
        }

        $response['done'] = !$result['hasMore'];

        return $response;
    }

    public static function eraseOrder(\WC_Order $order): void
    {
        global $wpdb;

        $table = AdmissionStore::tableName();
        $ids = $wpdb->get_col($wpdb->prepare(
            "SELECT token_id FROM {$table} WHERE order_id = %d",
            $order->get_id(),
        ));

        if (!is_array($ids) || $ids === []) {
            return;
        }

        foreach ($ids as $tokenId) {
            $row = self::fetchRow((string) $tokenId);

            if ($row !== null) {
                self::eraseRow($row);
            }
        }
    }

    private static function eraseRow(array $row): bool
    {
        global $wpdb;

        if (self::retentionReason($row) !== null) {
            return false;
        }

        $reported = AdmissionStore::SETTLEMENT_REPORTED;
        $orderId = (int) $row['order_id'];

        $updated = $wpdb->query($wpdb->prepare(
            'UPDATE ' . AdmissionStore::tableName() . "
             SET order_id = 0,
                 sealed_token = '',
                 settlement_event_id = '',
                 settlement_error = '',
                 state = CASE WHEN settlement_status = %s THEN state ELSE %s END,
                 settlement_kind = CASE WHEN settlement_status = %s THEN settlement_kind ELSE '' END,
                 settlement_attempts = CASE WHEN settlement_status = %s THEN settlement_attempts ELSE 0 END,
                 settlement_next_at = CASE WHEN settlement_status = %s THEN settlement_next_at ELSE 0 END,
                 settlement_status = CASE WHEN settlement_status = %s THEN settlement_status ELSE '' END,
                 updated_at = %d
             WHERE token_id = %s AND order_id = %d AND settlement_status <> %s",
            $reported,
            AdmissionStore::STATE_RELEASED,
            $reported,
            $reported,
            $reported,
            $reported,
            time(),
            (string) $row['token_id'],
            $orderId,
            AdmissionStore::SETTLEMENT_PENDING,
        ));

        if (!is_int($updated) || $updated < 1) {
            return false;
        }

        self::unlinkOrderItems($orderId, (string) $row['token_id']);

        return true;
    }

    private static function retentionReason(array $row): ?string
    {
        if ((string) $row['settlement_status'] === AdmissionStore::SETTLEMENT_PENDING) {
            return 'pending';
        }

        $orderId = (int) $row['order_id'];

        if ($orderId <= 0 || !function_exists('wc_get_order')) {
            return null;
        }

        $order = wc_get_order($orderId);

        if (!$order instanceof \WC_Order) {
            return null;
        }

        if ((string) $row['settlement_status'] === AdmissionStore::SETTLEMENT_REPORTED) {
            return null;
        }

        return in_array($order->get_status(), self::ACTIVE_ORDER_STATUSES, true) ? 'active' : null;
    }

    private static function unlinkOrderItems(int $orderId, string $tokenId): void
    {
        if ($orderId <= 0 || $tokenId === '' || !function_exists('wc_get_order')) {
            return;
        }

        $order = wc_get_order($orderId);

        if (!$order instanceof \WC_Order) {
            return;
        }

        foreach ($order->get_items() as $item) {
            if ((string) $item->get_meta(CheckoutGate::ITEM_TOKEN_ID) !== $tokenId) {
                continue;
            }

            $dirty = false;

            foreach ([CheckoutGate::ITEM_TOKEN_ID, CheckoutGate::ITEM_DROP_ID, CheckoutGate::ITEM_ITEM_REF] as $key) {
                if ($item->get_meta($key) === '') {
                    continue;
                }

                $dirty = true;
                $item->delete_meta_data($key);
            }

            if ($dirty) {
                $item->save();
            }
        }
    }

    private static function admissionRowsForEmail(string $emailAddress, int $page): array
    {
        $email = sanitize_email($emailAddress);

        if ($email === '' || !is_email($email) || !AdmissionStore::isInstalled() || !function_exists('wc_get_orders')) {
            return ['rows' => [], 'hasMore' => false];
        }

        $page = max(1, $page);
        $user = get_user_by('email', $email);
        $queries = [['billing_email' => $email]];

        if ($user instanceof \WP_User) {
            $queries[] = ['customer_id' => (int) $user->ID];
        }

        $orderIds = [];
        $hasMore = false;

        foreach ($queries as $filter) {
            $result = wc_get_orders($filter + [
                'status' => 'any',
                'limit' => self::PAGE_SIZE,
                'page' => $page,
                'paginate' => true,
                'orderby' => 'ID',
                'order' => 'ASC',
            ]);

            $orders = is_object($result) && isset($result->orders) ? $result->orders : $result;
            $maxPages = is_object($result) && isset($result->max_num_pages) ? (int) $result->max_num_pages : 0;

            if ($page < $maxPages) {
                $hasMore = true;
            }

            if (!is_array($orders)) {
                continue;
            }

            foreach ($orders as $order) {
                if ($order instanceof \WC_Order) {
                    $orderIds[] = $order->get_id();
                }
            }
        }

        $orderIds = array_values(array_unique(array_filter($orderIds, static fn (int $id): bool => $id > 0)));

        return ['rows' => self::rowsForOrders($orderIds), 'hasMore' => $hasMore];
    }

    private static function rowsForOrders(array $orderIds): array
    {
        global $wpdb;

        if ($orderIds === []) {
            return [];
        }

        $placeholders = implode(', ', array_fill(0, count($orderIds), '%d'));
        $rows = $wpdb->get_results($wpdb->prepare(
            'SELECT token_id, drop_id, item_ref, quantity, state, settlement_status, settlement_outcome, order_id, created_at, settled_at
             FROM ' . AdmissionStore::tableName() . "
             WHERE order_id IN ({$placeholders})
             ORDER BY order_id ASC",
            ...$orderIds,
        ), ARRAY_A);

        return is_array($rows) ? $rows : [];
    }

    private static function fetchRow(string $tokenId): ?array
    {
        global $wpdb;

        $row = $wpdb->get_row($wpdb->prepare(
            'SELECT token_id, state, settlement_status, order_id FROM ' . AdmissionStore::tableName() . ' WHERE token_id = %s',
            $tokenId,
        ), ARRAY_A);

        return is_array($row) ? $row : null;
    }

    private static function exportFields(array $row): array
    {
        return [
            ['name' => __('Order ID', 'drop-control-woocommerce'), 'value' => (string) (int) $row['order_id']],
            ['name' => __('Drop ID', 'drop-control-woocommerce'), 'value' => (string) $row['drop_id']],
            ['name' => __('Item reference', 'drop-control-woocommerce'), 'value' => (string) $row['item_ref']],
            ['name' => __('Quantity', 'drop-control-woocommerce'), 'value' => (string) (int) $row['quantity']],
            ['name' => __('Admission token ID', 'drop-control-woocommerce'), 'value' => (string) $row['token_id']],
            ['name' => __('Admission state', 'drop-control-woocommerce'), 'value' => (string) $row['state']],
            ['name' => __('Settlement status', 'drop-control-woocommerce'), 'value' => (string) $row['settlement_status']],
            ['name' => __('Settlement outcome', 'drop-control-woocommerce'), 'value' => (string) $row['settlement_outcome']],
            ['name' => __('Recorded at', 'drop-control-woocommerce'), 'value' => self::isoTime((int) $row['created_at'])],
            ['name' => __('Settled at', 'drop-control-woocommerce'), 'value' => self::isoTime((int) $row['settled_at'])],
        ];
    }

    private static function isoTime(int $epoch): string
    {
        return $epoch > 0 ? gmdate('c', $epoch) : '';
    }
}
