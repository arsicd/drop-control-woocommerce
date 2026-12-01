<?php
/**
 * Plugin Name:       Drop Control for WooCommerce
 * Plugin URI:        https://drop-control.dev
 * Description:       Drop Control Partner Contract v1 consumer: protected drops, admission hand-off, and settlement for WooCommerce.
 * Version:           0.2.1
 * Requires at least: 6.4
 * Requires PHP:      8.1
 * Author:            Drop Control
 * License:           MIT
 * License URI:       https://opensource.org/license/mit
 * Text Domain:       drop-control-woocommerce
 * WC requires at least: 8.6
 * WC tested up to:   11.3.1
 */

declare(strict_types=1);

use DropControl\Woo\WordPress\Plugin;

defined('ABSPATH') || exit;

defined('DC_WOO_VERSION') || define('DC_WOO_VERSION', '0.2.1');
defined('DC_WOO_FILE') || define('DC_WOO_FILE', __FILE__);
defined('DC_WOO_DIR') || define('DC_WOO_DIR', __DIR__);

spl_autoload_register(static function (string $class): void {
    $prefix = 'DropControl\\Woo\\';

    if (strncmp($class, $prefix, strlen($prefix)) !== 0) {
        return;
    }

    $path = __DIR__ . '/src/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';

    if (is_file($path)) {
        require $path;
    }
});

register_activation_hook(__FILE__, [Plugin::class, 'activate']);
register_deactivation_hook(__FILE__, [Plugin::class, 'deactivate']);

add_action('before_woocommerce_init', static function (): void {
    if (!class_exists(\Automattic\WooCommerce\Utilities\FeaturesUtil::class)) {
        return;
    }

    \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('custom_order_tables', __FILE__, true);
    \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('cart_checkout_blocks', __FILE__, true);
});

add_action('plugins_loaded', static function (): void {
    if (!class_exists('WooCommerce')) {
        add_action('admin_notices', static function (): void {
            if (!current_user_can('activate_plugins')) {
                return;
            }

            echo '<div class="notice notice-error"><p>';
            echo esc_html__('Drop Control requires WooCommerce to be installed and active.', 'drop-control-woocommerce');
            echo '</p></div>';
        });

        return;
    }

    Plugin::init();
});
