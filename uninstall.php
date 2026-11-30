<?php

declare(strict_types=1);

defined('WP_UNINSTALL_PLUGIN') || exit;

global $wpdb;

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

foreach (
    [
        'dc_woo_tenant_id',
        'dc_woo_root_secret',
        'dc_woo_admin_origin',
        'dc_woo_shopper_origin',
        'dc_woo_protection_state',
        'dc_woo_db_version',
    ] as $option
) {
    delete_option($option);
}

$itemMeta = $wpdb->prefix . 'woocommerce_order_itemmeta';

if ((string) $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $itemMeta)) === $itemMeta) {
    $wpdb->query(
        "DELETE FROM {$itemMeta} WHERE meta_key IN ('_dc_token_id', '_dc_drop_id', '_dc_item_ref')",
    );
}
