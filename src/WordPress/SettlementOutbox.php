<?php

declare(strict_types=1);

namespace DropControl\Woo\WordPress;

use DropControl\Woo\Settlement\SettlementClient;
use DropControl\Woo\Settlement\SettlementResult;

final class SettlementOutbox
{
    public const HOOK = 'dc_woo_settle_order';
    public const RETRY_HOOK = 'dc_woo_settle_retry';
    public const SWEEP_HOOK = 'dc_woo_settlement_sweep';
    public const GROUP = 'drop-control-woocommerce';
    public const SWEEP_INTERVAL = 60;
    public const KIND_CONVERTED = SettlementClient::CONVERTED;
    public const KIND_RELEASED = SettlementClient::RELEASED;
    public const MAX_ATTEMPTS = 6;
    public const BATCH_SIZE = 20;
    public const HEARTBEAT_OPTION = 'dc_woo_settlement_heartbeat';
    public const DISPATCH_STALE_SECONDS = 300;

    private static bool $registered = false;

    public static function register(): void
    {
        if (self::$registered) {
            return;
        }

        self::$registered = true;

        add_action('woocommerce_order_status_processing', [self::class, 'enqueueConversion'], 10, 2);
        add_action('woocommerce_order_status_completed', [self::class, 'enqueueConversion'], 10, 2);
        add_action('woocommerce_payment_complete', [self::class, 'enqueueConversion'], 10, 1);

        add_action('woocommerce_order_status_cancelled', [self::class, 'enqueueRelease'], 10, 2);
        add_action('woocommerce_trash_order', [self::class, 'enqueueRelease'], 10, 1);
        add_action('woocommerce_before_delete_order', [self::class, 'enqueueRelease'], 10, 1);

        add_action('woocommerce_order_status_failed', [self::class, 'dequeueFailed'], 10, 1);

        add_action(self::HOOK, [self::class, 'dispatch']);
        add_action(self::RETRY_HOOK, [self::class, 'dispatch']);
        add_action(self::SWEEP_HOOK, [self::class, 'sweep']);
        add_action('init', [self::class, 'ensureSweep']);
    }

    public static function unscheduleAll(): void
    {
        $ready = (did_action('init') || doing_action('init')) && function_exists('as_unschedule_all_actions');

        foreach ([self::SWEEP_HOOK, self::HOOK, self::RETRY_HOOK] as $hook) {
            if ($ready) {
                as_unschedule_all_actions($hook, [], self::GROUP);

                continue;
            }

            self::deletePendingActions($hook);
        }
    }

    public static function ensureSweep(): void
    {
        if (!function_exists('as_schedule_recurring_action') || !function_exists('as_has_scheduled_action')) {
            return;
        }

        if (as_has_scheduled_action(self::SWEEP_HOOK, [], self::GROUP) !== false) {
            return;
        }

        as_schedule_recurring_action(time() + self::SWEEP_INTERVAL, self::SWEEP_INTERVAL, self::SWEEP_HOOK, [], self::GROUP);
    }

    public static function enqueueConversion(int|string $orderId): void
    {
        $orderId = (int) $orderId;

        if ($orderId <= 0 || AdmissionStore::queueConversionForOrder($orderId) < 1) {
            return;
        }

        self::enqueueDispatch();
    }

    public static function dequeueFailed(int|string $orderId): void
    {
        AdmissionStore::dequeueUnreportedForOrder((int) $orderId);
    }

    public static function enqueueRelease(int|string $orderId): void
    {
        $orderId = (int) $orderId;

        if ($orderId <= 0 || AdmissionStore::releaseAndQueueOrder($orderId) < 1) {
            return;
        }

        self::enqueueDispatch();
    }

    public static function dispatch(): void
    {
        self::processDue(self::BATCH_SIZE);
    }

    public static function kick(): void
    {
        self::enqueueDispatch();
    }

    public static function sweep(): void
    {
        self::processDue(self::BATCH_SIZE * 5);
    }

    public static function backoffSeconds(int $attempts): int
    {
        return (int) min(3600, 30 * (2 ** max(0, $attempts - 1)));
    }

    public static function enqueueDispatch(): void
    {
        if (!function_exists('as_enqueue_async_action')) {
            return;
        }

        self::ensureSweep();

        if (function_exists('as_has_scheduled_action') && as_has_scheduled_action(self::HOOK, [], self::GROUP) !== false) {
            return;
        }

        as_enqueue_async_action(self::HOOK, [], self::GROUP);
    }

    private static function processDue(int $limit): void
    {
        self::recordHeartbeat();

        $rows = AdmissionStore::dueOutboxBatch($limit);

        if ($rows === []) {
            return;
        }

        $config = Options::config();

        if (!$config->paired() || $config->config === null) {
            $delayed = [];

            foreach ($rows as $row) {
                $nextAt = AdmissionStore::recordOutboxFailure($row['token_id'], $row['event_id'], $row['attempts'] + 1, true, (string) $config->status);

                if ($nextAt > 0) {
                    $delayed[] = $nextAt;
                }
            }

            self::scheduleRetryAt($delayed);

            return;
        }

        $client = new SettlementClient($config->config, new WpHttpTransport());
        $groups = [];
        $delayed = [];

        foreach ($rows as $row) {
            if ($row['tenant_id'] !== $config->config->tenantId) {
                AdmissionStore::recordOutboxFailure($row['token_id'], $row['event_id'], $row['attempts'] + 1, false, 'tenant_mismatch');

                continue;
            }

            $token = SecretBox::decrypt($row['sealed_token']);

            if ($token === null || $token === '') {
                AdmissionStore::recordOutboxFailure($row['token_id'], $row['event_id'], $row['attempts'] + 1, false, 'unseal_failed');

                continue;
            }

            $key = $row['event_id'] . '|' . $row['kind'];
            $groups[$key]['event_id'] = $row['event_id'];
            $groups[$key]['kind'] = $row['kind'];
            $groups[$key]['rows'][] = $row + ['token' => $token];
        }

        foreach ($groups as $group) {
            $nextAt = self::settleGroup($client, $group);

            if ($nextAt > 0) {
                $delayed[] = $nextAt;
            }
        }

        self::scheduleRetryAt($delayed);
    }

    private static function settleGroup(SettlementClient $client, array $group): int
    {
        $result = $client->settleOnce($group['event_id'], $group['kind'], array_column($group['rows'], 'token'));

        if ($result->ok) {
            $outcomes = [];

            foreach ($result->tokens as $ack) {
                if (is_array($ack) && is_string($ack['tokenId'] ?? null) && is_string($ack['outcome'] ?? null)) {
                    $outcomes[$ack['tokenId']] = $ack['outcome'];
                }
            }

            foreach ($group['rows'] as $row) {
                AdmissionStore::recordOutboxSuccess(
                    $row['token_id'],
                    $row['order_id'],
                    $group['kind'],
                    $row['event_id'],
                    $outcomes[$row['token_id']] ?? 'reported',
                );

                self::eraseAnonymizedOrder((int) $row['order_id']);
            }

            return 0;
        }

        $reason = (string) ($result->reason ?? SettlementResult::REFUSED);
        $scheduleAt = 0;

        foreach ($group['rows'] as $row) {
            $nextAt = AdmissionStore::recordOutboxFailure($row['token_id'], $row['event_id'], $row['attempts'] + 1, $result->retryable, $reason);

            if ($nextAt > 0) {
                $scheduleAt = $scheduleAt === 0 ? $nextAt : min($scheduleAt, $nextAt);
            }
        }

        return $scheduleAt;
    }

    private static function eraseAnonymizedOrder(int $orderId): void
    {
        if ($orderId <= 0 || !function_exists('wc_get_order')) {
            return;
        }

        $order = wc_get_order($orderId);

        if ($order instanceof \WC_Order && wc_string_to_bool((string) $order->get_meta('_anonymized'))) {
            Privacy::eraseOrder($order);
        }
    }

    public static function lastDispatchAt(): int
    {
        return (int) get_option(self::HEARTBEAT_OPTION, 0);
    }

    public static function clearHeartbeat(): void
    {
        delete_option(self::HEARTBEAT_OPTION);
    }

    private static function recordHeartbeat(): void
    {
        update_option(self::HEARTBEAT_OPTION, time(), false);
    }

    private static function deletePendingActions(string $hook): void
    {
        global $wpdb;

        $actions = $wpdb->prefix . 'actionscheduler_actions';

        if ((string) $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $actions)) !== $actions) {
            return;
        }

        $wpdb->query($wpdb->prepare(
            "DELETE FROM {$actions} WHERE hook = %s AND status = %s",
            $hook,
            'pending',
        ));
    }

    private static function scheduleRetryAt(array $times): void
    {
        if ($times === [] || !function_exists('as_schedule_single_action')) {
            return;
        }

        $scheduleAt = min($times);

        if (function_exists('as_has_scheduled_action') && as_has_scheduled_action(self::RETRY_HOOK, [], self::GROUP) !== false) {
            return;
        }

        as_schedule_single_action($scheduleAt, self::RETRY_HOOK, [], self::GROUP);
    }
}
