<?php

declare(strict_types=1);

namespace DropControl\Woo\WordPress;

use DropControl\Woo\Account\AccountClient;
use DropControl\Woo\Account\AccountResult;
use DropControl\Woo\Catalog\ItemResolver;
use DropControl\Woo\Config\ConfigOutcome;
use DropControl\Woo\Protection\ProtectionSnapshot;

final class Diagnostics
{
    public const PAGE = 'dc-woo-doctor';

    public static function register(): void
    {
        add_action('admin_menu', static function (): void {
            add_submenu_page(
                'woocommerce',
                __('Drop Control Doctor', 'drop-control-woocommerce'),
                __('Drop Control', 'drop-control-woocommerce'),
                'manage_woocommerce',
                self::PAGE,
                [self::class, 'render'],
            );
        });
    }

    public static function render(): void
    {
        if (!current_user_can('manage_woocommerce')) {
            return;
        }

        $config = Options::config();
        $report = self::report($config);

        echo '<div class="wrap"><h1>' . esc_html__('Drop Control Doctor', 'drop-control-woocommerce') . '</h1>';
        echo '<table class="widefat striped"><tbody>';

        foreach ($report as $row) {
            echo '<tr><th style="width:220px">' . esc_html($row['label']) . '</th>';
            echo '<td><strong>' . esc_html($row['value']) . '</strong>';
            if (($row['detail'] ?? '') !== '') {
                echo '<br><span class="description">' . esc_html((string) $row['detail']) . '</span>';
            }
            echo '</td></tr>';
        }

        echo '</tbody></table></div>';
    }

    /**
     * @return list<array{label:string, value:string, detail?:string}>
     */
    public static function report(?ConfigOutcome $config = null): array
    {
        $config ??= Options::config();
        $rows = [];

        $rows[] = [
            'label' => __('Crypto (ext-sodium)', 'drop-control-woocommerce'),
            'value' => function_exists('sodium_crypto_sign_verify_detached') ? __('available', 'drop-control-woocommerce') : __('missing', 'drop-control-woocommerce'),
        ];

        $rows[] = self::handoffRow();
        $rows[] = self::admissionsRow();
        $rows[] = self::settlementRow();

        $rows[] = [
            'label' => __('Pairing', 'drop-control-woocommerce'),
            'value' => $config->status,
            'detail' => $config->error ?? '',
        ];

        if ($config->paired() && $config->config !== null) {
            $account = (new AccountClient($config->config, new WpHttpTransport()))->getAccount();
            $rows[] = self::accountRow($account);
            $rows = array_merge($rows, self::protectionRows());
        } elseif ($config->status === ConfigOutcome::MISCONFIGURED) {
            $rows[] = [
                'label' => __('Posture', 'drop-control-woocommerce'),
                'value' => __('fail closed', 'drop-control-woocommerce'),
                'detail' => __('Protected items cannot be purchased until configuration is corrected.', 'drop-control-woocommerce'),
            ];
        } else {
            $rows[] = [
                'label' => __('Posture', 'drop-control-woocommerce'),
                'value' => __('normal shopping allowed', 'drop-control-woocommerce'),
                'detail' => __('Not paired; Drop Control does not gate any products.', 'drop-control-woocommerce'),
            ];
        }

        return $rows;
    }

    private static function handoffRow(): array
    {
        $returnUrl = Handoff::returnUrl();
        $checkoutUrl = function_exists('wc_get_checkout_url') ? wc_get_checkout_url() : '';
        $validReturn = (bool) preg_match('#^https?://#i', $returnUrl);
        $validCheckout = is_string($checkoutUrl) && (bool) preg_match('#^https?://#i', $checkoutUrl);
        $registered = Handoff::isRegistered();

        if ($registered && $validReturn && $validCheckout) {
            return [
                'label' => __('Checkout hand-off route', 'drop-control-woocommerce'),
                'value' => __('registered', 'drop-control-woocommerce'),
                'detail' => sprintf('%s → %s', $returnUrl, $checkoutUrl),
            ];
        }

        $issues = [];
        if (!$registered) {
            $issues[] = 'hooks not registered';
        }
        if (!$validReturn) {
            $issues[] = 'invalid returnUrl';
        }
        if (!$validCheckout) {
            $issues[] = 'WooCommerce checkout page URL is missing';
        }

        return [
            'label' => __('Checkout hand-off route', 'drop-control-woocommerce'),
            'value' => __('misconfigured', 'drop-control-woocommerce'),
            'detail' => implode(' · ', $issues),
        ];
    }

    private static function admissionsRow(): array
    {
        $installed = AdmissionStore::isInstalled();
        $current = AdmissionStore::schemaVersion();
        $uptodate = $current === (string) AdmissionStore::DB_VERSION;
        $atomic = $installed && AdmissionStore::supportsAtomicTransactions();

        if ($installed && $uptodate && $atomic) {
            return [
                'label' => __('Admissions store', 'drop-control-woocommerce'),
                'value' => __('ready', 'drop-control-woocommerce'),
                'detail' => sprintf('%s · schema %s', AdmissionStore::tableName(), $current),
            ];
        }

        $issues = [];
        if (!$installed) {
            $issues[] = 'table missing';
        }
        if (!$uptodate) {
            $issues[] = sprintf('schema %s, expected %s', $current === '' ? 'none' : $current, (string) AdmissionStore::DB_VERSION);
        }
        if ($installed && !$atomic) {
            $issues[] = 'storage engine does not support atomic claims';
        }

        return [
            'label' => __('Admissions store', 'drop-control-woocommerce'),
            'value' => __('not ready', 'drop-control-woocommerce'),
            'detail' => implode(' · ', $issues),
        ];
    }

    private static function settlementRow(): array
    {
        $scheduler = function_exists('as_enqueue_async_action') && class_exists('ActionScheduler_Store');

        if (!AdmissionStore::isInstalled()) {
            return [
                'label' => __('Settlement outbox', 'drop-control-woocommerce'),
                'value' => __('not ready', 'drop-control-woocommerce'),
                'detail' => 'admissions store missing',
            ];
        }

        $counts = AdmissionStore::settlementCounts();
        $detail = sprintf(
            'pending %d · reported %d · failed %d · %s',
            $counts[AdmissionStore::SETTLEMENT_PENDING],
            $counts[AdmissionStore::SETTLEMENT_REPORTED],
            $counts[AdmissionStore::SETTLEMENT_FAILED],
            $scheduler ? 'scheduler available' : 'scheduler missing',
        );

        return [
            'label' => __('Settlement outbox', 'drop-control-woocommerce'),
            'value' => $scheduler && $counts[AdmissionStore::SETTLEMENT_FAILED] === 0 ? __('ready', 'drop-control-woocommerce') : __('degraded', 'drop-control-woocommerce'),
            'detail' => $detail,
        ];
    }

    /**
     * @return array{label:string, value:string, detail?:string}
     */
    private static function accountRow(AccountResult $account): array
    {
        if ($account->ok && is_array($account->account)) {
            $plan = (string) ($account->account['plan'] ?? 'unknown');
            $usage = $account->account['usage'] ?? null;
            $detail = '';

            if (is_array($usage)) {
                $detail = sprintf(
                    'used %s of %s · %s remaining',
                    (string) ($usage['used'] ?? '?'),
                    (string) ($usage['allowance'] ?? '?'),
                    (string) ($usage['remaining'] ?? '?'),
                );
            }

            return [
                'label' => __('Account whoami', 'drop-control-woocommerce'),
                'value' => sprintf('ok (plan: %s)', $plan),
                'detail' => $detail,
            ];
        }

        return [
            'label' => __('Account whoami', 'drop-control-woocommerce'),
            'value' => (string) ($account->reason ?? AccountResult::UNEXPECTED),
            'detail' => (string) ($account->error ?? ''),
        ];
    }

    /**
     * @return list<array{label:string, value:string, detail?:string}>
     */
    private static function protectionRows(): array
    {
        $rows = [];
        $service = Options::service();

        if ($service === null) {
            return $rows;
        }

        $snapshot = $service->read();
        $count = count($snapshot->items);
        $age = $snapshot->fetchedAt > 0 ? max(0, time() - $snapshot->fetchedAt) : null;

        $detail = [];
        if ($snapshot->kind === ProtectionSnapshot::STALE) {
            $detail[] = sprintf('serving last-known-good from %s ago', $age === null ? '?' : $age . 's');
        }
        if ($snapshot->reason !== null) {
            $detail[] = 'reason: ' . $snapshot->reason;
        }

        $rows[] = [
            'label' => __('Protection pull', 'drop-control-woocommerce'),
            'value' => sprintf('%s · %d protected item(s)', $snapshot->kind, $count),
            'detail' => implode(' · ', $detail),
        ];

        $unresolved = (new ItemResolver())->unresolved(array_keys($snapshot->items));

        $rows[] = [
            'label' => __('Item reference resolution', 'drop-control-woocommerce'),
            'value' => $unresolved === []
                ? __('all protected refs resolve', 'drop-control-woocommerce')
                : sprintf('degraded · %d unresolved ref(s)', count($unresolved)),
            'detail' => $unresolved === []
                ? ''
                : implode(', ', $unresolved) . ' — these drops are flagged in /shell but map to no product here.',
        ];

        return $rows;
    }
}
