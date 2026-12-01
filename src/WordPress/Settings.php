<?php

declare(strict_types=1);

namespace DropControl\Woo\WordPress;

final class Settings
{
    public const PAGE = 'dc-woo-settings';

    public static function register(): void
    {
        add_action('admin_menu', static function (): void {
            add_submenu_page(
                'woocommerce',
                __('Drop Control Settings', 'drop-control-woocommerce'),
                __('Drop Control Settings', 'drop-control-woocommerce'),
                'manage_woocommerce',
                self::PAGE,
                [self::class, 'render'],
            );
        });

        add_action('admin_post_dc_woo_save', [self::class, 'handleSave']);

        add_filter('plugin_action_links_' . plugin_basename(DC_WOO_FILE), [self::class, 'actionLinks']);
    }

    public static function actionLinks(array $links): array
    {
        if (!current_user_can('manage_woocommerce')) {
            return $links;
        }

        array_unshift($links, sprintf(
            '<a href="%s">%s</a>',
            esc_url(admin_url('admin.php?page=' . self::PAGE)),
            esc_html__('Settings', 'drop-control-woocommerce'),
        ));

        return $links;
    }

    public static function handleSave(): void
    {
        if (!current_user_can('manage_woocommerce')) {
            wp_die(esc_html__('You are not allowed to manage Drop Control settings.', 'drop-control-woocommerce'));
        }

        check_admin_referer('dc_woo_save');

        $fields = ['DC_TENANT_ID', 'DC_ADMIN_ORIGIN', 'DC_SHOPPER_ORIGIN'];

        foreach ($fields as $field) {
            $option = Options::optionName($field);

            if ($option === '' || defined($field)) {
                continue;
            }

            $raw = isset($_POST[$field]) ? sanitize_text_field(wp_unslash((string) $_POST[$field])) : '';
            update_option($option, trim($raw), false);
        }

        if (!Options::secretConstantDefined()) {
            $submitted = isset($_POST['DC_ROOT_SECRET']) ? trim((string) wp_unslash((string) $_POST['DC_ROOT_SECRET'])) : '';

            if ($submitted === '' && isset($_POST['dc_clear_secret'])) {
                Options::storeSecret('');
            } elseif ($submitted !== '' && $submitted !== Options::secretSentinel()) {
                Options::storeSecret($submitted);
            }
        }

        Options::clearProtection();

        $config = Options::config();

        if ($config->paired() && $config->config !== null) {
            AdmissionStore::rearmFailedForTenant($config->config->tenantId);
            SettlementOutbox::kick();
        }

        wp_safe_redirect(add_query_arg('dc_saved', '1', admin_url('admin.php?page=' . self::PAGE)));
        exit;
    }

    public static function render(): void
    {
        if (!current_user_can('manage_woocommerce')) {
            return;
        }

        $notice = isset($_GET['dc_saved']) ? __('Settings saved.', 'drop-control-woocommerce') : '';

        echo '<div class="wrap"><h1>' . esc_html__('Drop Control Settings', 'drop-control-woocommerce') . '</h1>';

        if ($notice !== '') {
            echo '<div class="notice notice-success"><p>' . esc_html($notice) . '</p></div>';
        }

        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        wp_nonce_field('dc_woo_save');
        echo '<input type="hidden" name="action" value="dc_woo_save">';
        echo '<table class="form-table"><tbody>';

        self::textField('DC_TENANT_ID', __('DC_TENANT_ID (partner:<slug>)', 'drop-control-woocommerce'));
        self::secretField();
        self::textField('DC_ADMIN_ORIGIN', __('DC_ADMIN_ORIGIN', 'drop-control-woocommerce'));
        self::textField('DC_SHOPPER_ORIGIN', __('DC_SHOPPER_ORIGIN', 'drop-control-woocommerce'));

        echo '</tbody></table>';
        echo '<p class="submit"><button type="submit" class="button button-primary">';
        echo esc_html__('Save changes', 'drop-control-woocommerce') . '</button></p>';
        echo '</form>';

        self::handoffSection();

        echo '<p><a class="button" href="' . esc_url(admin_url('admin.php?page=' . Diagnostics::PAGE)) . '">';
        echo esc_html__('Open Doctor', 'drop-control-woocommerce') . '</a></p>';

        echo '</div>';
    }

    private static function handoffSection(): void
    {
        $url = Handoff::returnUrl();

        echo '<h2>' . esc_html__('Checkout Destination (returnUrl)', 'drop-control-woocommerce') . '</h2>';
        echo '<table class="form-table"><tbody>';
        echo '<tr><th scope="row"><label for="dc-woo-return-url">' . esc_html__('Hand-off URL', 'drop-control-woocommerce') . '</label></th><td>';
        echo '<div class="dc-returnurl">';
        echo '<input type="text" readonly class="regular-text code dc-returnurl-value" id="dc-woo-return-url" value="' . esc_attr($url) . '" onclick="this.select()"> ';
        echo '<button type="button" class="button dc-returnurl-copy" data-url="' . esc_attr($url) . '">' . esc_html__('Copy', 'drop-control-woocommerce') . '</button>';
        echo '<span class="dc-returnurl-done" style="color:#1a7f37;display:none"> ' . esc_html__('Copied', 'drop-control-woocommerce') . '</span>';
        echo '</div>';
        echo '<p class="description">' . esc_html__('Paste this URL as the Checkout Destination when authoring a drop in Drop Control /shell. Works with any WordPress permalink structure.', 'drop-control-woocommerce') . '</p>';
        echo '</td></tr>';
        echo '</tbody></table>';
        echo '<script>' . self::copyReturnUrlScript() . '</script>';
    }

    private static function copyReturnUrlScript(): string
    {
        return <<<'JS'
(function () {
  var btn = document.querySelector('.dc-returnurl-copy');
  if (!btn) { return; }
  btn.addEventListener('click', function () {
    var row = btn.closest ? btn.closest('.dc-returnurl') : null;
    var val = btn.getAttribute('data-url') || '';
    var done = row ? row.querySelector('.dc-returnurl-done') : null;
    var finish = function () {
      if (done) { done.style.display = 'inline'; setTimeout(function () { done.style.display = 'none'; }, 1500); }
    };
    if (navigator.clipboard && navigator.clipboard.writeText) {
      navigator.clipboard.writeText(val).then(finish, finish);
    } else {
      var input = row ? row.querySelector('.dc-returnurl-value') : null;
      if (input) { input.select(); document.execCommand('copy'); }
      finish();
    }
  });
})();
JS;
    }

    private static function textField(string $constant, string $label): void
    {
        $defined = defined($constant);
        $option = Options::optionName($constant);
        $value = $defined ? (string) constant($constant) : (string) get_option($option, '');

        echo '<tr><th scope="row"><label for="' . esc_attr($constant) . '">' . esc_html($label) . '</label></th><td>';
        echo '<input type="text" class="regular-text" id="' . esc_attr($constant) . '" name="' . esc_attr($constant) . '" value="' . esc_attr($value) . '"';
        echo $defined ? ' disabled' : '';
        echo '>';
        if ($defined) {
            echo '<p class="description">' . esc_html__('Defined as a constant; the stored option is ignored.', 'drop-control-woocommerce') . '</p>';
        }
        echo '</td></tr>';
    }

    private static function secretField(): void
    {
        $defined = Options::secretConstantDefined();
        $stored = Options::hasStoredSecret();

        echo '<tr><th scope="row"><label for="DC_ROOT_SECRET">' . esc_html__('DC_ROOT_SECRET', 'drop-control-woocommerce') . '</label></th><td>';

        if ($defined) {
            echo '<input type="text" class="regular-text" value="' . esc_attr__('*** defined in wp-config.php ***', 'drop-control-woocommerce') . '" disabled>';
        } else {
            echo '<input type="password" class="regular-text" id="DC_ROOT_SECRET" name="DC_ROOT_SECRET" value="" autocomplete="new-password" placeholder="';
            echo $stored
                ? esc_attr__('secret is stored — leave blank to keep it', 'drop-control-woocommerce')
                : esc_attr__('paste the pairing root secret', 'drop-control-woocommerce');
            echo '">';

            if ($stored) {
                echo '<p><label><input type="checkbox" name="dc_clear_secret" value="1"> ';
                echo esc_html__('Remove the stored secret', 'drop-control-woocommerce') . '</label></p>';
            }
        }

        echo '<p class="description">' . esc_html__('Stored encrypted at rest (sodium secretbox, keyed from your WordPress salt) and never shown again once saved.', 'drop-control-woocommerce') . '</p>';
        echo '</td></tr>';
    }
}
