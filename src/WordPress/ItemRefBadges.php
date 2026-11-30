<?php

declare(strict_types=1);

namespace DropControl\Woo\WordPress;

use DropControl\Woo\Catalog\ItemRef;

final class ItemRefBadges
{
    public static function register(): void
    {
        add_action('woocommerce_product_options_general_product_data', [self::class, 'productField']);
        add_action('woocommerce_variation_options_pricing', [self::class, 'variationField'], 10, 3);
        add_action('admin_print_footer_scripts', [self::class, 'printScript']);
    }

    public static function productField(): void
    {
        global $post;

        $product = $post instanceof \WP_Post ? wc_get_product($post->ID) : false;

        if (!$product instanceof \WC_Product) {
            return;
        }

        echo '<div class="options_group show_if_simple">';

        if ($product->is_type('simple')) {
            echo self::copyMarkup(
                __('Drop Control item reference', 'drop-control-woocommerce'),
                ItemRef::forProduct($product->get_id()),
            );
        } else {
            echo '<p class="form-field">' . esc_html__('Use the per-variation Drop Control references in the Variations tab.', 'drop-control-woocommerce') . '</p>';
        }

        echo '</div>';
    }

    public static function variationField(int $loop, array $variationData, \WP_Post $variation): void
    {
        $variationId = (int) ($variation->ID ?? 0);
        $parentId = (int) ($variation->post_parent ?? 0);

        if ($variationId <= 0 || $parentId <= 0) {
            return;
        }

        $ref = ItemRef::forVariation($parentId, $variationId);

        echo '<p class="form-row form-row-full dc-itemref">';
        echo '<label>' . esc_html__('Drop Control item reference', 'drop-control-woocommerce') . '</label>';
        echo '<input type="text" readonly class="dc-itemref-value" value="' . esc_attr($ref) . '" style="width:100%" onclick="this.select()">';
        echo '<button type="button" class="button dc-itemref-copy" data-ref="' . esc_attr($ref) . '">';
        echo esc_html__('Copy', 'drop-control-woocommerce') . '</button>';
        echo '<span class="dc-itemref-done" style="color:#1a7f37;display:none"> ' . esc_html__('Copied', 'drop-control-woocommerce') . '</span>';
        echo '</p>';
    }

    /**
     * @return string
     */
    private static function copyMarkup(string $label, string $ref): string
    {
        $html = '<p class="form-field dc-itemref">';
        $html .= '<label>' . esc_html($label) . '</label>';
        $html .= '<span class="dc-itemref-wrap">';
        $html .= '<input type="text" readonly class="dc-itemref-value" value="' . esc_attr($ref) . '" style="max-width:320px" onclick="this.select()">';
        $html .= '<button type="button" class="button dc-itemref-copy" data-ref="' . esc_attr($ref) . '">';
        $html .= esc_html__('Copy', 'drop-control-woocommerce');
        $html .= '</button>';
        $html .= '</span>';
        $html .= '<span class="dc-itemref-done" style="color:#1a7f37;display:none"> ' . esc_html__('Copied', 'drop-control-woocommerce') . '</span>';
        $html .= '</p>';

        return $html;
    }

    public static function printScript(): void
    {
        if (self::isProductScreen()) {
            echo '<script id="dc-woo-itemref-inline">' . self::inlineCopyScript() . '</script>';
        }
    }

    private static function isProductScreen(): bool
    {
        $screen = function_exists('get_current_screen') ? get_current_screen() : null;

        return $screen !== null && $screen->id === 'product';
    }

    private static function inlineCopyScript(): string
    {
        return <<<'JS'
document.addEventListener('click', function (event) {
  var button = event.target.closest ? event.target.closest('.dc-itemref-copy') : null;
  if (!button) { return; }
  event.preventDefault();
  var ref = button.getAttribute('data-ref') || '';
  var row = button.closest ? button.closest('.dc-itemref') : null;
  var done = row ? row.querySelector('.dc-itemref-done') : null;
  var finish = function () {
    if (done) { done.style.display = 'inline'; setTimeout(function () { done.style.display = 'none'; }, 1500); }
  };
  if (navigator.clipboard && navigator.clipboard.writeText) {
    navigator.clipboard.writeText(ref).then(finish, finish);
  } else {
    var input = row ? row.querySelector('.dc-itemref-value') : null;
    if (input) { input.select(); document.execCommand('copy'); }
    finish();
  }
});
JS;
    }
}
