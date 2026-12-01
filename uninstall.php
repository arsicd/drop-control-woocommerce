<?php

declare(strict_types=1);

defined('WP_UNINSTALL_PLUGIN') || exit;

global $wpdb;

$slug = 'drop-control-woocommerce';
$thisFile = is_string(WP_UNINSTALL_PLUGIN) ? WP_UNINSTALL_PLUGIN : '';
$thisDir = str_contains($thisFile, '/') ? explode('/', $thisFile, 2)[0] : basename(__DIR__);
$options = [
    'dc_woo_tenant_id',
    'dc_woo_root_secret',
    'dc_woo_admin_origin',
    'dc_woo_shopper_origin',
    'dc_woo_protection_state',
    'dc_woo_db_version',
    'dc_woo_settlement_heartbeat',
];
$activePlugins = (array) get_option('active_plugins', []);

if (function_exists('is_multisite') && is_multisite()) {
    $activePlugins = array_merge($activePlugins, array_keys((array) get_site_option('active_sitewide_plugins', [])));
}

$sibling = null;

foreach ($activePlugins as $active) {
    $active = (string) $active;

    if (!str_contains($active, '/')) {
        continue;
    }

    $activeDir = explode('/', $active, 2)[0];

    if ($activeDir !== $thisDir && basename($active) === $slug . '.php' && is_file(WP_PLUGIN_DIR . '/' . $active)) {
        $sibling = $activeDir;

        break;
    }
}

if ($sibling === null && defined('WP_PLUGIN_DIR') && is_dir(WP_PLUGIN_DIR)) {
    foreach ((array) scandir(WP_PLUGIN_DIR) as $entry) {
        if (!is_string($entry) || $entry === '.' || $entry === '..' || $entry === $thisDir) {
            continue;
        }

        if (is_file(WP_PLUGIN_DIR . '/' . $entry . '/' . $slug . '.php')) {
            $sibling = $entry;

            break;
        }
    }
}

if ($sibling !== null) {
    error_log(sprintf(
        'Drop Control for WooCommerce: uninstall of %s skipped its data cleanup because another copy of the plugin is installed in %s.',
        $thisDir,
        $sibling,
    ));

    return;
}

$hooks = ['dc_woo_settlement_sweep', 'dc_woo_settle_order', 'dc_woo_settle_retry'];
$ready = (did_action('init') || doing_action('init')) && function_exists('as_unschedule_all_actions');

foreach ($hooks as $hook) {
    if ($ready) {
        as_unschedule_all_actions($hook, [], 'drop-control-woocommerce');

        continue;
    }

    $actions = $wpdb->prefix . 'actionscheduler_actions';

    if ((string) $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $actions)) === $actions) {
        $wpdb->query($wpdb->prepare(
            "DELETE FROM {$actions} WHERE hook = %s AND status = 'pending'",
            $hook,
        ));
    }
}

$wpdb->query('DROP TABLE IF EXISTS ' . $wpdb->prefix . 'dc_woo_admissions');

foreach ($options as $option) {
    delete_option($option);
}

$itemMeta = $wpdb->prefix . 'woocommerce_order_itemmeta';

if ((string) $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $itemMeta)) === $itemMeta) {
    $wpdb->query(
        "DELETE FROM {$itemMeta} WHERE meta_key IN ('_dc_token_id', '_dc_drop_id', '_dc_item_ref')",
    );
}
