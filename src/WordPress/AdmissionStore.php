<?php

declare(strict_types=1);

namespace DropControl\Woo\WordPress;

final class AdmissionStore
{
    public const DB_VERSION = 2;

    public const TABLE_SUFFIX = 'dc_woo_admissions';

    public const VERSION_OPTION = 'dc_woo_db_version';

    public const STATE_REDEEMED = 'redeemed';
    public const STATE_RELEASED = 'released';

    public const SETTLEMENT_PENDING = 'pending';
    public const SETTLEMENT_REPORTED = 'reported';
    public const SETTLEMENT_FAILED = 'failed';

    private const REBINDABLE = ['failed', 'checkout-draft'];

    private const LEASE_SECONDS = 30;

    public static function tableName(): string
    {
        global $wpdb;

        return $wpdb->prefix . self::TABLE_SUFFIX;
    }

    public static function install(): void
    {
        global $wpdb;

        if (!function_exists('dbDelta')) {
            require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        }

        $table = self::tableName();
        $charset = $wpdb->get_charset_collate();

        dbDelta("CREATE TABLE {$table} (
            token_id VARBINARY(64) NOT NULL,
            tenant_id VARCHAR(128) NOT NULL,
            drop_id VARCHAR(128) NOT NULL,
            item_ref VARCHAR(128) NOT NULL,
            quantity INT UNSIGNED NOT NULL,
            sealed_token TEXT NOT NULL,
            state VARCHAR(24) NOT NULL,
            order_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
            settlement_kind VARCHAR(16) NOT NULL DEFAULT '',
            settlement_status VARCHAR(16) NOT NULL DEFAULT '',
            settlement_event_id VARCHAR(128) NOT NULL DEFAULT '',
            settlement_attempts SMALLINT UNSIGNED NOT NULL DEFAULT 0,
            settlement_outcome VARCHAR(32) NOT NULL DEFAULT '',
            settlement_error VARCHAR(191) NOT NULL DEFAULT '',
            settlement_next_at BIGINT UNSIGNED NOT NULL DEFAULT 0,
            settled_at BIGINT UNSIGNED NOT NULL DEFAULT 0,
            created_at BIGINT UNSIGNED NOT NULL,
            updated_at BIGINT UNSIGNED NOT NULL,
            PRIMARY KEY  (token_id),
            KEY order_id (order_id),
            KEY settlement_due (settlement_status, settlement_next_at)
        ) {$charset};");

        update_option(self::VERSION_OPTION, (string) self::DB_VERSION, false);
    }

    public static function ensureInstalled(): void
    {
        if ((string) get_option(self::VERSION_OPTION, '') === (string) self::DB_VERSION) {
            return;
        }

        self::install();
    }

    public static function isInstalled(): bool
    {
        global $wpdb;

        $table = self::tableName();
        $found = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table));

        return is_string($found) && $found === $table;
    }

    public static function schemaVersion(): string
    {
        return (string) get_option(self::VERSION_OPTION, '');
    }

    public static function supportsAtomicTransactions(): bool
    {
        global $wpdb;

        static $cached = null;

        if ($cached !== null) {
            return $cached;
        }

        $engine = $wpdb->get_var($wpdb->prepare(
            'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s',
            self::tableName(),
        ));

        $cached = is_string($engine) && strcasecmp($engine, 'InnoDB') === 0;

        return $cached;
    }

    public static function claimOrder(int $orderId, array $claims): ClaimResult
    {
        global $wpdb;

        if ($orderId <= 0) {
            return new ClaimResult(false, ClaimResult::UNRESOLVED);
        }

        if ($claims === []) {
            return new ClaimResult(true, ClaimResult::OK);
        }

        $seen = [];

        foreach ($claims as $claim) {
            if (isset($seen[$claim['tokenId']])) {
                return new ClaimResult(false, ClaimResult::DUPLICATE, $claim['tokenId']);
            }

            $seen[$claim['tokenId']] = true;
        }

        if (!self::supportsAtomicTransactions()) {
            return new ClaimResult(false, ClaimResult::STORE_UNAVAILABLE);
        }

        $table = self::tableName();
        $now = time();
        $wpdb->query('START TRANSACTION');

        try {
            foreach ($claims as $claim) {
                $sealed = SecretBox::encrypt($claim['token']);

                if ($sealed === null) {
                    throw new \RuntimeException('admission token could not be sealed');
                }

                $inserted = $wpdb->query($wpdb->prepare(
                    "INSERT IGNORE INTO {$table}
                        (token_id, tenant_id, drop_id, item_ref, quantity, sealed_token, state, order_id, created_at, updated_at)
                     VALUES (%s, %s, %s, %s, %d, %s, %s, %d, %d, %d)",
                    $claim['tokenId'],
                    $claim['tenantId'],
                    $claim['dropId'],
                    $claim['itemRef'],
                    $claim['quantity'],
                    $sealed,
                    self::STATE_REDEEMED,
                    $orderId,
                    $now,
                    $now,
                ));

                if ($inserted === false) {
                    throw new \RuntimeException('admission insert failed');
                }

                if ($inserted > 0) {
                    continue;
                }

                $existing = $wpdb->get_row($wpdb->prepare(
                    "SELECT state, order_id, settlement_status FROM {$table} WHERE token_id = %s FOR UPDATE",
                    $claim['tokenId'],
                ), ARRAY_A);

                if (!is_array($existing)) {
                    throw new \RuntimeException('admission row vanished after a conflicting insert');
                }

                $existingOrderId = (int) $existing['order_id'];
                $reported = (string) $existing['settlement_status'] === self::SETTLEMENT_REPORTED;

                if ((string) $existing['state'] === self::STATE_RELEASED || $reported) {
                    throw new AdmissionClaimException(ClaimResult::RELEASED, (string) $claim['tokenId']);
                }

                if ($existingOrderId !== $orderId && !self::rebindable($existingOrderId)) {
                    throw new AdmissionClaimException(ClaimResult::CONFLICT, (string) $claim['tokenId']);
                }

                $updated = $wpdb->update(
                    $table,
                    [
                        'state' => self::STATE_REDEEMED,
                        'order_id' => $orderId,
                        'tenant_id' => $claim['tenantId'],
                        'drop_id' => $claim['dropId'],
                        'item_ref' => $claim['itemRef'],
                        'quantity' => $claim['quantity'],
                        'sealed_token' => $sealed,
                        'settlement_kind' => '',
                        'settlement_status' => '',
                        'settlement_event_id' => '',
                        'settlement_attempts' => 0,
                        'settlement_outcome' => '',
                        'settlement_error' => '',
                        'settlement_next_at' => 0,
                        'settled_at' => 0,
                        'updated_at' => $now,
                    ],
                    ['token_id' => $claim['tokenId']],
                );

                if ($updated === false) {
                    throw new \RuntimeException('admission update failed');
                }
            }

            $wpdb->query('COMMIT');
        } catch (AdmissionClaimException $e) {
            $wpdb->query('ROLLBACK');

            return new ClaimResult(false, $e->reason, $e->tokenId);
        } catch (\Throwable $e) {
            $wpdb->query('ROLLBACK');

            return new ClaimResult(false, ClaimResult::STORE_UNAVAILABLE);
        }

        return new ClaimResult(true, ClaimResult::OK);
    }

    public static function queueConversionForOrder(int $orderId): int
    {
        return $orderId <= 0 ? 0 : self::queueOutbox($orderId, SettlementOutbox::KIND_CONVERTED);
    }

    public static function releaseAndQueueOrder(int $orderId): int
    {
        return $orderId <= 0 ? 0 : self::queueOutbox($orderId, SettlementOutbox::KIND_RELEASED);
    }

    public static function queueOutbox(int $orderId, string $kind): int
    {
        global $wpdb;

        if ($orderId <= 0 || !in_array($kind, [SettlementOutbox::KIND_CONVERTED, SettlementOutbox::KIND_RELEASED], true)) {
            return 0;
        }

        $table = self::tableName();
        $now = time();

        if ($kind === SettlementOutbox::KIND_CONVERTED) {
            $queued = $wpdb->query($wpdb->prepare(
                "UPDATE {$table}
                 SET settlement_kind = %s,
                     settlement_status = %s,
                     settlement_event_id = CONCAT('woo:', order_id, ':', %s, ':', CAST(token_id AS CHAR)),
                     settlement_attempts = 0,
                     settlement_outcome = '',
                     settlement_error = '',
                     settlement_next_at = %d,
                     updated_at = %d
                 WHERE order_id = %d
                   AND state = %s
                   AND settlement_status = ''
                   AND sealed_token <> ''",
                $kind,
                self::SETTLEMENT_PENDING,
                $kind,
                $now,
                $now,
                $orderId,
                self::STATE_REDEEMED,
            ));

            return is_int($queued) ? $queued : 0;
        }

        $queued = $wpdb->query($wpdb->prepare(
            "UPDATE {$table}
             SET state = %s,
                 settlement_kind = %s,
                 settlement_status = %s,
                 settlement_event_id = CONCAT('woo:', order_id, ':', %s, ':', CAST(token_id AS CHAR)),
                 settlement_attempts = 0,
                 settlement_outcome = '',
                 settlement_error = '',
                 settlement_next_at = %d,
                 updated_at = %d
             WHERE order_id = %d
               AND state = %s
               AND sealed_token <> ''
               AND settlement_status <> %s
               AND NOT (settlement_kind = %s AND settlement_status IN (%s, %s))",
            self::STATE_RELEASED,
            $kind,
            self::SETTLEMENT_PENDING,
            $kind,
            $now,
            $now,
            $orderId,
            self::STATE_REDEEMED,
            self::SETTLEMENT_REPORTED,
            SettlementOutbox::KIND_RELEASED,
            self::SETTLEMENT_PENDING,
            self::SETTLEMENT_FAILED,
        ));

        $wpdb->query($wpdb->prepare(
            "UPDATE {$table}
             SET state = %s,
                 updated_at = %d
             WHERE order_id = %d AND state = %s",
            self::STATE_RELEASED,
            $now,
            $orderId,
            self::STATE_REDEEMED,
        ));

        return is_int($queued) ? $queued : 0;
    }

    public static function dueOutboxBatch(int $limit = 20): array
    {
        $rows = self::selectDueRows(max(1, $limit));

        if ($rows === []) {
            return [];
        }

        if (self::supportsAtomicTransactions()) {
            $claimed = self::leaseRows(array_column($rows, 'token_id'));
            $rows = array_values(array_filter($rows, static fn (array $row): bool => isset($claimed[(string) $row['token_id']])));
        }

        return array_map(static fn (array $row): array => [
            'token_id' => (string) $row['token_id'],
            'tenant_id' => (string) $row['tenant_id'],
            'order_id' => (int) $row['order_id'],
            'event_id' => (string) $row['settlement_event_id'],
            'kind' => (string) $row['settlement_kind'],
            'attempts' => (int) $row['settlement_attempts'],
            'sealed_token' => (string) $row['sealed_token'],
        ], $rows);
    }

    public static function recordOutboxFailure(string $tokenId, string $eventId, int $attempts, bool $retryable, string $error): int
    {
        global $wpdb;

        $now = time();
        $retrying = $retryable && $attempts < SettlementOutbox::MAX_ATTEMPTS;
        $nextAt = $retrying ? $now + SettlementOutbox::backoffSeconds($attempts) : 0;

        $wpdb->update(
            self::tableName(),
            [
                'settlement_attempts' => $attempts,
                'settlement_error' => mb_substr($error, 0, 191),
                'settlement_next_at' => $nextAt,
                'settlement_status' => $retrying ? self::SETTLEMENT_PENDING : self::SETTLEMENT_FAILED,
                'updated_at' => $now,
            ],
            [
                'token_id' => $tokenId,
                'settlement_status' => self::SETTLEMENT_PENDING,
                'settlement_event_id' => $eventId,
            ],
        );

        return $nextAt;
    }

    public static function recordOutboxSuccess(string $tokenId, int $orderId, string $kind, string $eventId, string $outcome): void
    {
        global $wpdb;

        $now = time();

        $wpdb->query($wpdb->prepare(
            'UPDATE ' . self::tableName() . "
             SET settlement_kind = %s,
                 settlement_event_id = %s,
                 settlement_status = %s,
                 settlement_outcome = %s,
                 settlement_error = '',
                 settlement_next_at = 0,
                 settled_at = %d,
                 updated_at = %d,
                 sealed_token = ''
             WHERE token_id = %s AND order_id = %d",
            $kind,
            $eventId,
            self::SETTLEMENT_REPORTED,
            $outcome,
            $now,
            $now,
            $tokenId,
            $orderId,
        ));
    }

    public static function eventId(int $orderId, string $kind, string $tokenId): string
    {
        return sprintf('woo:%d:%s:%s', $orderId, $kind, $tokenId);
    }

    public static function dequeueUnreportedForOrder(int $orderId): int
    {
        global $wpdb;

        if ($orderId <= 0) {
            return 0;
        }

        $updated = $wpdb->query($wpdb->prepare(
            'UPDATE ' . self::tableName() . "
             SET settlement_kind = '',
                 settlement_status = '',
                 settlement_event_id = '',
                 settlement_attempts = 0,
                 settlement_outcome = '',
                 settlement_error = '',
                 settlement_next_at = 0,
                 updated_at = %d
             WHERE order_id = %d AND state = %s AND settlement_status <> %s",
            time(),
            $orderId,
            self::STATE_REDEEMED,
            self::SETTLEMENT_REPORTED,
        ));

        return is_int($updated) ? $updated : 0;
    }

    public static function settlementCounts(): array
    {
        global $wpdb;

        $installed = self::isInstalled();
        $rows = $installed ? $wpdb->get_results(
            'SELECT settlement_status, COUNT(*) AS total FROM ' . self::tableName() . " WHERE settlement_status <> '' GROUP BY settlement_status",
            ARRAY_A,
        ) : [];

        $counts = [self::SETTLEMENT_PENDING => 0, self::SETTLEMENT_REPORTED => 0, self::SETTLEMENT_FAILED => 0];

        if (is_array($rows)) {
            foreach ($rows as $row) {
                $status = (string) ($row['settlement_status'] ?? '');

                if (array_key_exists($status, $counts)) {
                    $counts[$status] = (int) ($row['total'] ?? 0);
                }
            }
        }

        return $counts;
    }

    public static function pendingBacklog(int $dueBefore): array
    {
        global $wpdb;

        if (!self::isInstalled()) {
            return ['pending' => 0, 'overdue' => 0, 'oldest_due' => 0];
        }

        $row = $wpdb->get_row($wpdb->prepare(
            'SELECT COUNT(*) AS pending,
                    SUM(CASE WHEN settlement_next_at <= %d THEN 1 ELSE 0 END) AS overdue,
                    MIN(CASE WHEN settlement_next_at <= %d THEN CASE WHEN settlement_next_at > 0 THEN settlement_next_at ELSE updated_at END ELSE NULL END) AS oldest_due
             FROM ' . self::tableName() . ' WHERE settlement_status = %s',
            $dueBefore,
            $dueBefore,
            self::SETTLEMENT_PENDING,
        ), ARRAY_A);

        return [
            'pending' => is_array($row) ? (int) ($row['pending'] ?? 0) : 0,
            'overdue' => is_array($row) ? (int) ($row['overdue'] ?? 0) : 0,
            'oldest_due' => is_array($row) ? (int) ($row['oldest_due'] ?? 0) : 0,
        ];
    }

    public static function rearmFailedForTenant(string $tenantId): int
    {
        global $wpdb;

        if ($tenantId === '') {
            return 0;
        }

        $now = time();
        $updated = $wpdb->query($wpdb->prepare(
            'UPDATE ' . self::tableName() . "
             SET settlement_status = %s,
                 settlement_attempts = 0,
                 settlement_error = '',
                 settlement_next_at = %d,
                 updated_at = %d
             WHERE settlement_status = %s AND tenant_id = %s AND sealed_token <> '' AND settlement_error NOT IN (%s, %s)",
            self::SETTLEMENT_PENDING,
            $now,
            $now,
            self::SETTLEMENT_FAILED,
            $tenantId,
            'refused',
            'unseal_failed',
        ));

        return is_int($updated) ? $updated : 0;
    }

    public static function canClaimForOrder(string $tokenId, ?int $orderId): bool
    {
        global $wpdb;

        $row = $wpdb->get_row($wpdb->prepare(
            'SELECT state, order_id, settlement_status FROM ' . self::tableName() . ' WHERE token_id = %s',
            $tokenId,
        ), ARRAY_A);

        if (!is_array($row)) {
            return true;
        }

        if ((string) $row['state'] === self::STATE_RELEASED || (string) $row['settlement_status'] === self::SETTLEMENT_REPORTED) {
            return false;
        }

        $existingOrderId = (int) $row['order_id'];

        if ($orderId === null || $orderId <= 0) {
            return self::rebindable($existingOrderId, (string) $row['settlement_status']);
        }

        return $existingOrderId === $orderId || self::rebindable($existingOrderId, (string) $row['settlement_status']);
    }

    public static function find(string $tokenId): ?array
    {
        global $wpdb;

        $row = $wpdb->get_row($wpdb->prepare(
            'SELECT state, order_id FROM ' . self::tableName() . ' WHERE token_id = %s',
            $tokenId,
        ), ARRAY_A);

        if (!is_array($row)) {
            return null;
        }

        return ['state' => (string) $row['state'], 'order_id' => (int) $row['order_id']];
    }

    private static function selectDueRows(int $limit): array
    {
        global $wpdb;

        $rows = $wpdb->get_results($wpdb->prepare(
            'SELECT token_id, tenant_id, order_id, settlement_event_id, settlement_kind, settlement_attempts, sealed_token
             FROM ' . self::tableName() . "
             WHERE settlement_status = %s AND settlement_next_at <= %d
             ORDER BY settlement_next_at ASC
             LIMIT %d",
            self::SETTLEMENT_PENDING,
            time(),
            $limit,
        ), ARRAY_A);

        return is_array($rows) ? $rows : [];
    }

    private static function leaseRows(array $tokenIds): array
    {
        global $wpdb;

        if ($tokenIds === []) {
            return [];
        }

        $table = self::tableName();
        $placeholders = implode(', ', array_fill(0, count($tokenIds), '%s'));

        if ($wpdb->query('START TRANSACTION') === false) {
            return [];
        }

        $now = time();
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT token_id FROM {$table}
             WHERE token_id IN ({$placeholders}) AND settlement_status = %s AND settlement_next_at <= %d
             FOR UPDATE",
            ...array_merge($tokenIds, [self::SETTLEMENT_PENDING, $now]),
        ), ARRAY_A);

        if (!is_array($rows) || $rows === []) {
            $wpdb->query('COMMIT');

            return [];
        }

        $claimed = array_map(static fn (array $row): string => (string) $row['token_id'], $rows);
        $claimedPlaceholders = implode(', ', array_fill(0, count($claimed), '%s'));
        $leased = $wpdb->query($wpdb->prepare(
            "UPDATE {$table}
             SET settlement_next_at = %d, updated_at = %d
             WHERE token_id IN ({$claimedPlaceholders}) AND settlement_status = %s",
            ...array_merge([$now + self::LEASE_SECONDS, $now], $claimed, [self::SETTLEMENT_PENDING]),
        ));

        if ($leased === false) {
            $wpdb->query('ROLLBACK');

            return [];
        }

        $wpdb->query('COMMIT');

        return array_fill_keys($claimed, true);
    }

    private static function rebindable(int $orderId, string $settlementStatus = ''): bool
    {
        if ($settlementStatus === self::SETTLEMENT_REPORTED) {
            return false;
        }

        if ($orderId <= 0) {
            return true;
        }

        if (!function_exists('wc_get_order')) {
            return false;
        }

        $order = wc_get_order($orderId);

        if (!$order instanceof \WC_Order) {
            return true;
        }

        return in_array($order->get_status(), self::REBINDABLE, true);
    }
}
