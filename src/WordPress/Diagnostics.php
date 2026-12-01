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

        add_action('admin_post_dc_woo_refresh', [self::class, 'handleRefresh']);
    }

    public static function handleRefresh(): void
    {
        if (!current_user_can('manage_woocommerce')) {
            wp_die(esc_html__('You are not allowed to manage Drop Control diagnostics.', 'drop-control-woocommerce'));
        }

        check_admin_referer('dc_woo_refresh');

        $service = Options::service();

        if ($service === null) {
            wp_safe_redirect(add_query_arg('dc_refreshed', 'unpaired', admin_url('admin.php?page=' . self::PAGE)));
            exit;
        }

        $snapshot = $service->read(true);
        $status = $snapshot->kind === ProtectionSnapshot::READY ? 'ok' : $snapshot->kind;

        wp_safe_redirect(add_query_arg('dc_refreshed', $status, admin_url('admin.php?page=' . self::PAGE)));
        exit;
    }

    public static function render(): void
    {
        if (!current_user_can('manage_woocommerce')) {
            return;
        }

        $config = Options::config();
        $report = self::report($config);
        $refreshed = isset($_GET['dc_refreshed']) ? sanitize_key((string) wp_unslash($_GET['dc_refreshed'])) : '';

        echo '<div class="wrap"><h1>' . esc_html__('Drop Control Doctor', 'drop-control-woocommerce') . '</h1>';

        if ($refreshed === 'ok') {
            echo '<div class="notice notice-success"><p>';
            echo esc_html__('Refreshed the protection pull from Drop Control. Drop Control caches protection responses for up to a minute, so a drop you just published may take that long to appear.', 'drop-control-woocommerce');
            echo '</p></div>';
        } elseif ($refreshed === ProtectionSnapshot::STALE || $refreshed === ProtectionSnapshot::UNAVAILABLE) {
            echo '<div class="notice notice-warning"><p>';
            echo esc_html__('Could not pull a fresh protection map from Drop Control; see the Protection pull row below.', 'drop-control-woocommerce');
            echo '</p></div>';
        }

        if ($config->paired() && $config->config !== null) {
            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
            wp_nonce_field('dc_woo_refresh');
            echo '<input type="hidden" name="action" value="dc_woo_refresh">';
            echo '<p><button type="submit" class="button">';
            echo esc_html__('Refresh protection now', 'drop-control-woocommerce') . '</button></p>';
            echo '</form>';
        }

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
    public static function report(?ConfigOutcome $config = null, bool $force = false): array
    {
        $config ??= Options::config();
        $rows = [];

        $rows[] = [
            'label' => __('Crypto (ext-sodium)', 'drop-control-woocommerce'),
            'value' => function_exists('sodium_crypto_sign_verify_detached') ? __('available', 'drop-control-woocommerce') : __('missing', 'drop-control-woocommerce'),
        ];

        $rows[] = self::handoffRow();
        $rows[] = self::installRow();
        $rows[] = self::admissionsRow();
        $rows[] = self::settlementRow();
        $rows[] = self::settlementPolicyRow();

        $rows[] = [
            'label' => __('Pairing', 'drop-control-woocommerce'),
            'value' => $config->status,
            'detail' => $config->error ?? '',
        ];

        if ($config->paired() && $config->config !== null) {
            $account = (new AccountClient($config->config, new WpHttpTransport()))->getAccount();
            $rows[] = self::accountRow($account);
            $rows = array_merge($rows, self::protectionRows($force));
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

    private static function installRow(): array
    {
        $slug = 'drop-control-woocommerce';
        $canonical = function_exists('plugin_basename') ? plugin_basename(DC_WOO_FILE) : $slug . '/' . basename(DC_WOO_FILE);
        $dir = explode('/', $canonical, 2)[0];
        $duplicates = [];

        if (!function_exists('get_plugins') && defined('ABSPATH') && is_file(ABSPATH . 'wp-admin/includes/plugin.php')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }

        if (function_exists('get_plugins')) {
            foreach (array_keys(get_plugins()) as $plugin) {
                $plugin = (string) $plugin;

                if (!str_contains($plugin, '/')) {
                    continue;
                }

                $other = explode('/', $plugin, 2)[0];

                if ($other !== $dir && basename($plugin) === $slug . '.php') {
                    $duplicates[$other] = $other;
                }
            }
        }

        $duplicates = array_values($duplicates);

        if ($dir === $slug && $duplicates === []) {
            return [
                'label' => __('Plugin installation', 'drop-control-woocommerce'),
                'value' => __('canonical', 'drop-control-woocommerce'),
                'detail' => $canonical,
            ];
        }

        $activeDirs = [];
        $activePlugins = function_exists('get_option') ? (array) get_option('active_plugins', []) : [];

        if (function_exists('is_multisite') && is_multisite() && function_exists('get_site_option')) {
            $activePlugins = array_merge($activePlugins, array_keys((array) get_site_option('active_sitewide_plugins', [])));
        }

        foreach ($activePlugins as $active) {
            $active = (string) $active;

            if (str_contains($active, '/') && basename($active) === $slug . '.php') {
                $activeDirs[explode('/', $active, 2)[0]] = true;
            }
        }

        $issues = [];

        if ($dir !== $slug) {
            $otherCopies = array_values(array_filter($duplicates, static fn (string $d): bool => $d !== $slug));

            if (in_array($slug, $duplicates, true)) {
                $issues[] = sprintf(
                    'installed in %s while %s is also present; deactivate %s, make sure %s is active, and remove %s on disk over FTP/SSH. Do not use Plugins → Delete on an older copy: its uninstaller can erase the shared settings and admission records',
                    $dir,
                    $slug,
                    $dir,
                    $slug,
                    $dir,
                );
            } else {
                $issues[] = sprintf(
                    'installed in %s instead of %s; install drop-control-woocommerce.zip, deactivate %s, activate %s, and remove %s on disk over FTP/SSH. Do not use Plugins → Delete on an older copy: its uninstaller can erase the shared settings and admission records',
                    $dir,
                    $slug,
                    $dir,
                    $slug,
                    $dir,
                );
            }

            if ($otherCopies !== []) {
                $issues[] = 'additional copies present: ' . implode(', ', $otherCopies) . '; deactivate any active duplicate and remove it on disk over FTP/SSH';
            }
        } else {
            $activeDuplicates = array_values(array_filter($duplicates, static fn (string $d): bool => isset($activeDirs[$d])));

            if ($activeDuplicates !== []) {
                $issues[] = sprintf(
                    'duplicate copies present (%s; active: %s); deactivate the duplicate copy and remove it on disk over FTP/SSH. Do not use Plugins → Delete on an older copy: its uninstaller can erase the shared settings and admission records',
                    implode(', ', $duplicates),
                    implode(', ', $activeDuplicates),
                );
            } else {
                $issues[] = sprintf(
                    'duplicate copies present: %s; keep %s and remove the unused directory on disk over FTP/SSH. Do not use Plugins → Delete on an older copy: its uninstaller can erase the shared settings and admission records',
                    implode(', ', $duplicates),
                    $slug,
                );
            }
        }

        return [
            'label' => __('Plugin installation', 'drop-control-woocommerce'),
            'value' => __('degraded', 'drop-control-woocommerce'),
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

        $now = time();
        $counts = AdmissionStore::settlementCounts();
        $backlog = AdmissionStore::pendingBacklog($now);
        $lastDispatch = SettlementOutbox::lastDispatchAt();
        $dispatchAge = $lastDispatch > 0 ? max(0, $now - $lastDispatch) : null;
        $overdueAge = $backlog['oldest_due'] > 0 ? max(0, $now - $backlog['oldest_due']) : null;
        $stalled = $scheduler
            && $backlog['overdue'] > 0
            && ($overdueAge ?? 0) >= SettlementOutbox::DISPATCH_STALE_SECONDS
            && ($dispatchAge === null || $dispatchAge >= SettlementOutbox::DISPATCH_STALE_SECONDS);

        $detail = sprintf(
            'pending %d · reported %d · failed %d · %s',
            $backlog['pending'],
            $counts[AdmissionStore::SETTLEMENT_REPORTED],
            $counts[AdmissionStore::SETTLEMENT_FAILED],
            $scheduler ? 'scheduler installed' : 'scheduler missing',
        );

        if ($dispatchAge !== null) {
            $detail .= sprintf(' · last dispatch %s ago', self::duration($dispatchAge));
        }

        if ($backlog['pending'] > 0) {
            $detail .= sprintf(' · %d overdue', $backlog['overdue']);
        }

        if ($stalled) {
            $detail .= ' · dispatch stalled: the scheduler is not running this plugin\'s queue. Verify WP-Cron or the host cron runner.';
        }

        return [
            'label' => __('Settlement outbox', 'drop-control-woocommerce'),
            'value' => $scheduler && $counts[AdmissionStore::SETTLEMENT_FAILED] === 0 && !$stalled ? __('ready', 'drop-control-woocommerce') : __('degraded', 'drop-control-woocommerce'),
            'detail' => $detail,
        ];
    }

    private static function settlementPolicyRow(): array
    {
        return [
            'label' => __('Cancellation policy', 'drop-control-woocommerce'),
            'value' => __('conversion is terminal', 'drop-control-woocommerce'),
            'detail' => __('After Drop Control acknowledges an order\'s conversion, cancelling or refunding that order does not return the drop\'s counted stock. Cancel before the conversion is reported to release the claim. Refunds are not reported to Drop Control.', 'drop-control-woocommerce'),
        ];
    }

    private static function duration(int $seconds): string
    {
        if ($seconds < 60) {
            return sprintf('%ds', $seconds);
        }

        if ($seconds < 3600) {
            return sprintf('%dm', intdiv($seconds, 60));
        }

        if ($seconds < 86400) {
            return sprintf('%dh', intdiv($seconds, 3600));
        }

        return sprintf('%dd', intdiv($seconds, 86400));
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
    private static function protectionRows(bool $force = false): array
    {
        $rows = [];
        $service = Options::service();

        if ($service === null) {
            return $rows;
        }

        $snapshot = $service->read($force);
        $count = count($snapshot->items);
        $age = $snapshot->fetchedAt > 0 ? max(0, time() - $snapshot->fetchedAt) : null;

        $detail = [];
        if ($age !== null) {
            $detail[] = sprintf('pulled %s ago', self::duration($age));
        }
        if ($snapshot->kind === ProtectionSnapshot::STALE) {
            $detail[] = 'serving last-known-good';
        }
        if ($snapshot->reason !== null) {
            $detail[] = 'reason: ' . $snapshot->reason;
        }
        if ($snapshot->kind === ProtectionSnapshot::READY && $count === 0) {
            $detail[] = 'an empty pull can simply be older than the drop you just published; refresh to pull again';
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
