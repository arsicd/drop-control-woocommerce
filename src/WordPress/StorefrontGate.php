<?php

declare(strict_types=1);

namespace DropControl\Woo\WordPress;

use Automattic\WooCommerce\StoreApi\Exceptions\RouteException;
use DropControl\Woo\Catalog\ItemRef;
use DropControl\Woo\Catalog\ItemResolver;
use DropControl\Woo\Config\ConfigOutcome;
use DropControl\Woo\Protection\ProtectionSnapshot;
use DropControl\Woo\Storefront\Decision;
use DropControl\Woo\Storefront\DirectPurchase;

final class StorefrontGate
{
    public const AJAX_ACTION = 'dc_woo_protection';

    private static ?ProtectionSnapshot $snapshot = null;

    private static bool $loaded = false;

    private static bool $scripted = false;

    private static ?ItemResolver $resolver = null;

    private static ?string $authorizedHandoffRef = null;

    public static function register(): void
    {
        add_filter('woocommerce_add_to_cart_validation', [self::class, 'validateAddToCart'], 10, 6);
        add_action('woocommerce_store_api_validate_add_to_cart', [self::class, 'validateStoreApi'], 10, 2);

        add_action('woocommerce_before_add_to_cart_button', [self::class, 'renderFormSlot']);
        add_action('wp_enqueue_scripts', [self::class, 'frontendAssets']);
        add_action('wc_ajax_' . self::AJAX_ACTION, [self::class, 'ajaxStatus']);

        add_action('admin_notices', [self::class, 'adminNotice']);
    }

    public static function withAuthorizedHandoff(string $itemRef, callable $callback): mixed
    {
        $previous = self::$authorizedHandoffRef;
        self::$authorizedHandoffRef = $itemRef;

        try {
            return $callback();
        } finally {
            self::$authorizedHandoffRef = $previous;
        }
    }

    public static function frontendAssets(): void
    {
        if (is_admin() || Options::config()->status === ConfigOutcome::UNPAIRED) {
            return;
        }

        self::ensureScript();
    }

    public static function decision(string $itemRef): Decision
    {
        return DirectPurchase::decide(Options::config(), self::snapshot(true), $itemRef);
    }

    public static function validateAddToCart(bool $passed, int|string $productId, int|string $quantity = 1, int|string $variationId = 0, array $variations = [], array $cartItemData = []): bool
    {
        if (!$passed) {
            return false;
        }

        if (self::isStoreApiRequest()) {
            return true;
        }

        $itemRef = self::refFor((int) $productId, (int) $variationId);

        if ($itemRef === null) {
            return true;
        }

        if (self::$authorizedHandoffRef !== null && self::$authorizedHandoffRef === $itemRef) {
            return true;
        }

        $decision = self::decision($itemRef);

        if ($decision->allowed) {
            return true;
        }

        wc_add_notice(self::refusalMessage($decision), 'error');

        return false;
    }

    public static function validateStoreApi(\WC_Product $product, array $request): void
    {
        $variationId = $product->is_type('variation') ? $product->get_id() : 0;
        $productId = $product->is_type('variation') ? $product->get_parent_id() : $product->get_id();
        $itemRef = self::refFor($productId, $variationId);

        if ($itemRef === null) {
            return;
        }

        $decision = self::decision($itemRef);

        if ($decision->allowed) {
            return;
        }

        throw new RouteException('dc_woo_' . $decision->reason, self::refusalMessage($decision), 400);
    }

    public static function adminNotice(): void
    {
        if (!current_user_can('manage_woocommerce') || !self::adminNoticeScreen()) {
            return;
        }

        $config = Options::config();

        if ($config->status === ConfigOutcome::MISCONFIGURED) {
            self::notice('error', __('Drop Control is misconfigured, so protected items are failing closed. Fix the pairing in WooCommerce → Drop Control Settings.', 'drop-control-woocommerce'));

            return;
        }

        if (!$config->paired()) {
            return;
        }

        $snapshot = self::snapshot(false);

        if ($snapshot === null || $snapshot->kind === ProtectionSnapshot::UNAVAILABLE) {
            if ((new Options())->load() !== null) {
                self::notice('warning', __('Drop Control protection is unavailable, so protected items are failing closed. Check the Drop Control Doctor.', 'drop-control-woocommerce'));
            }

            return;
        }

        $unresolved = self::resolver()->unresolved(array_keys($snapshot->items));

        if ($unresolved !== []) {
            self::notice('warning', sprintf(
                __('Drop Control has %d protected item reference(s) that do not resolve to a published product or variation here: %s. Those drops cannot be purchased until the refs are corrected in the drop authoring shell.', 'drop-control-woocommerce'),
                count($unresolved),
                implode(', ', $unresolved),
            ));
        }
    }

    public static function renderFormSlot(): void
    {
        global $product;

        if (!$product instanceof \WC_Product || !$product->is_purchasable()) {
            return;
        }

        if ($product->is_type('variable')) {
            self::slot((string) $product->get_id(), 'variation');

            return;
        }

        if ($product->is_type('simple')) {
            self::slot((string) $product->get_id(), 'simple');
        }
    }

    public static function ajaxStatus(): void
    {
        nocache_headers();

        if (isset($_GET['product_ids'])) {
            $ids = array_values(array_filter(array_map('absint', explode(',', sanitize_text_field(wp_unslash((string) $_GET['product_ids']))))));
            $results = [];

            foreach (array_slice($ids, 0, 50) as $productId) {
                $product = $productId > 0 ? wc_get_product($productId) : false;

                if ($product instanceof \WC_Product) {
                    $results[(string) $productId] = self::entryPayload($product);
                }
            }

            wp_send_json(['ok' => true, 'products' => $results]);
        }

        $productId = isset($_GET['product_id']) ? absint(wp_unslash((string) $_GET['product_id'])) : 0;
        $product = $productId > 0 ? wc_get_product($productId) : false;

        if (!$product instanceof \WC_Product) {
            wp_send_json(['ok' => false], 404);
        }

        wp_send_json(self::entryPayload($product));
    }

    private static function entryPayload(\WC_Product $product): array
    {
        if ($product->is_type('variable')) {
            $variations = [];
            $posture = Decision::UNPROTECTED;

            foreach ($product->get_children() as $variationId) {
                $decision = self::decision(ItemRef::forVariation($product->get_id(), $variationId));
                $variations[(string) $variationId] = self::payload($decision);

                if (!$decision->allowed) {
                    $posture = $decision->reason;
                }
            }

            return [
                'ok' => true,
                'display' => 'variation',
                'posture' => $posture,
                'variations' => $variations,
            ];
        }

        if ($product->is_type('simple')) {
            $decision = self::decision(ItemRef::forProduct($product->get_id()));

            return self::payload($decision) + [
                'ok' => true,
                'display' => 'simple',
                'posture' => $decision->reason,
                'variations' => (object) [],
            ];
        }

        return ['ok' => false];
    }

    private static function slot(string $productId, string $display): void
    {
        self::ensureScript();

        $payload = wp_json_encode(['productId' => $productId, 'display' => $display], JSON_UNESCAPED_SLASHES);

        echo '<div class="dc-woo-gate" data-dc-woo-gate="' . esc_attr((string) $payload) . '">';
        echo '<div class="dc-woo-gate__badge" style="display:none"></div>';
        echo '</div>';
    }

    private static function payload(Decision $decision): array
    {
        return [
            'refuse' => !$decision->allowed,
            'reason' => $decision->reason,
            'state' => $decision->state,
            'entryUrl' => $decision->entryUrl,
        ];
    }

    private static function snapshot(bool $refresh): ?ProtectionSnapshot
    {
        if (!self::$loaded) {
            self::$loaded = true;
            $service = Options::service();
            self::$snapshot = $service === null ? null : ($refresh ? $service->read() : $service->current());
        }

        return self::$snapshot;
    }

    private static function adminNoticeScreen(): bool
    {
        if (!function_exists('get_current_screen')) {
            return true;
        }

        $screen = get_current_screen();

        if ($screen === null) {
            return true;
        }

        if ($screen->id === 'plugins' || $screen->id === 'product' || str_starts_with((string) $screen->id, 'edit-product')) {
            return true;
        }

        return (bool) preg_match('#^woocommerce(_page_|$)#', (string) $screen->id);
    }

    private static function resolver(): ItemResolver
    {
        return self::$resolver ??= new ItemResolver();
    }

    private static function isStoreApiRequest(): bool
    {
        if (!function_exists('WC') || !self::servingRestRequest()) {
            return false;
        }

        return method_exists(WC(), 'is_store_api_request') ? WC()->is_store_api_request() : self::storeApiRoute();
    }

    private static function servingRestRequest(): bool
    {
        if (function_exists('wp_is_serving_rest_request')) {
            return wp_is_serving_rest_request();
        }

        return defined('REST_REQUEST') && REST_REQUEST;
    }

    private static function storeApiRoute(): bool
    {
        if (isset($_SERVER['REQUEST_URI'])) {
            $path = wp_parse_url('/' . ltrim(wp_unslash((string) $_SERVER['REQUEST_URI']), '/'), PHP_URL_PATH);

            if (is_string($path) && str_contains(rawurldecode($path), '/' . trailingslashit(rest_get_url_prefix()) . 'wc/store/')) {
                return true;
            }
        }

        if (isset($_GET['rest_route']) && is_string($_GET['rest_route'])) {
            $route = '/' . ltrim(rawurldecode(sanitize_text_field(wp_unslash($_GET['rest_route']))), '/');

            return str_starts_with($route, '/wc/store/');
        }

        return false;
    }

    private static function refFor(int $productId, int $variationId): ?string
    {
        if ($variationId > 0) {
            return self::variationRef($productId, $variationId);
        }

        if ($productId <= 0) {
            return null;
        }

        $product = wc_get_product($productId);

        if ($product instanceof \WC_Product_Variation) {
            return self::variationRef($product->get_parent_id(), $product->get_id());
        }

        if (!$product instanceof \WC_Product || !$product->is_type('simple')) {
            return null;
        }

        $itemRef = ItemRef::forProduct($productId);

        return self::resolver()->resolves($itemRef) ? $itemRef : null;
    }

    private static function variationRef(int $parentId, int $variationId): ?string
    {
        $variation = wc_get_product($variationId);

        if (!$variation instanceof \WC_Product_Variation) {
            return null;
        }

        $actualParent = $variation->get_parent_id();

        if ($actualParent <= 0 || ($parentId > 0 && $parentId !== $actualParent)) {
            return null;
        }

        $itemRef = ItemRef::forVariation($actualParent, $variationId);

        return self::resolver()->resolves($itemRef) ? $itemRef : null;
    }

    private static function refusalMessage(Decision $decision): string
    {
        return match ($decision->reason) {
            Decision::PROTECTED => __('This item is part of a Drop Control drop and can only be purchased through the drop lobby.', 'drop-control-woocommerce'),
            Decision::MISCONFIGURED => __('This item cannot be purchased right now.', 'drop-control-woocommerce'),
            default => __('This item is temporarily unavailable. Please try again later.', 'drop-control-woocommerce'),
        };
    }

    private static function notice(string $type, string $message): void
    {
        echo '<div class="notice notice-' . esc_attr($type) . '"><p>' . esc_html($message) . '</p></div>';
    }

    private static function ensureScript(): void
    {
        if (self::$scripted) {
            return;
        }

        self::$scripted = true;

        if (wp_script_is('dc-woo-storefront', 'registered')) {
            wp_enqueue_script('dc-woo-storefront');

            return;
        }

        $config = wp_json_encode([
            'endpoint' => \WC_AJAX::get_endpoint(self::AJAX_ACTION),
            'protected' => __('Part of a drop — enter the lobby to claim.', 'drop-control-woocommerce'),
            'unavailable' => __('Currently unavailable.', 'drop-control-woocommerce'),
            'enter' => __('Enter the drop lobby', 'drop-control-woocommerce'),
            'scheduled' => __('Drop scheduled', 'drop-control-woocommerce'),
            'lobby' => __('Drop lobby open', 'drop-control-woocommerce'),
            'live' => __('Drop live', 'drop-control-woocommerce'),
            'paused' => __('Drop paused', 'drop-control-woocommerce'),
        ], JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP);

        $inline = str_replace('__DC_CONFIG__', (string) $config, self::script());

        wp_register_script('dc-woo-storefront', '', [], DC_WOO_VERSION, true);
        wp_add_inline_script('dc-woo-storefront', $inline);
        wp_enqueue_script('dc-woo-storefront');
    }

    private static function script(): string
    {
        return <<<'JS'
(function () {
  var cfg = __DC_CONFIG__;

  function request(productId) {
    return fetch(cfg.endpoint + '&product_id=' + encodeURIComponent(productId), {
      credentials: 'same-origin',
      headers: { 'Accept': 'application/json' }
    }).then(function (response) {
      return response.ok ? response.json() : null;
    }).catch(function () {
      return null;
    });
  }

  function requestBatch(productIds) {
    if (!productIds.length) { return Promise.resolve({}); }
    return fetch(cfg.endpoint + '&product_ids=' + encodeURIComponent(productIds.join(',')), {
      credentials: 'same-origin',
      headers: { 'Accept': 'application/json' }
    }).then(function (response) {
      return response.ok ? response.json() : null;
    }).then(function (data) {
      return data && data.ok && data.products ? data.products : {};
    }).catch(function () {
      return {};
    });
  }

  function renderBadge(gate, data) {
    var box = gate.querySelector('.dc-woo-gate__badge');
    if (!box) { return; }
    while (box.firstChild) { box.removeChild(box.firstChild); }
    if (!data || !data.refuse) {
      box.style.display = 'none';
      return;
    }
    var label = data.state && cfg[data.state] ? cfg[data.state]
      : (data.reason === 'protected' ? cfg.protected : cfg.unavailable);
    var line = document.createElement('p');
    line.className = 'dc-woo-gate__state';
    line.textContent = label;
    box.appendChild(line);
    if (data.reason === 'protected' && typeof data.entryUrl === 'string' && /^https?:\/\//i.test(data.entryUrl)) {
      var link = document.createElement('a');
      link.className = 'button dc-woo-gate__entry';
      link.textContent = cfg.enter;
      link.href = data.entryUrl;
      box.appendChild(link);
    }
    box.style.display = 'block';
  }

  function failClosed(gate) {
    renderBadge(gate, { refuse: true, reason: 'protection_unavailable' });
    toggleFormButton(gate, true);
  }

  function toggleFormButton(gate, refuse) {
    var form = gate.closest ? gate.closest('form.cart') : null;
    if (!form) { return; }
    var button = form.querySelector('.single_add_to_cart_button');
    if (button) { button.style.display = refuse ? 'none' : ''; }
  }

  function syncSimple(gate, data) {
    renderBadge(gate, data);
    toggleFormButton(gate, !!(data && data.refuse));
  }

  function syncVariation(gate, data) {
    var form = gate.closest ? gate.closest('form.cart') : null;
    if (!form) { return; }
    var states = data && data.variations ? data.variations : {};
    var sync = function () {
      var active = form.getAttribute('data-dc-active-variation') || '0';
      var state = states[active] || null;
      renderBadge(gate, state);
      toggleFormButton(gate, !!(state && state.refuse));
    };
    var forms = window.jQuery ? window.jQuery(form) : null;
    if (forms) {
      forms.on('found_variation', function (event, variation) {
        form.setAttribute('data-dc-active-variation', variation && variation.variation_id ? String(variation.variation_id) : '0');
        sync();
      });
      forms.on('reset_data', function () {
        form.removeAttribute('data-dc-active-variation');
        sync();
      });
    }
    sync();
  }

  function syncLoopControl(control, data) {
    if (!data || !data.refuse) { return; }
    var holder = control.parentNode;
    if (control.tagName === 'A') {
      control.style.pointerEvents = 'none';
      control.setAttribute('aria-disabled', 'true');
      control.setAttribute('href', '#');
    } else {
      control.disabled = true;
    }
    if (holder && !holder.querySelector('.dc-woo-gate__loop')) {
      var line = document.createElement('p');
      line.className = 'dc-woo-gate__loop';
      line.textContent = data.reason === 'protected' ? cfg.protected : cfg.unavailable;
      if (holder.insertBefore) { holder.insertBefore(line, control); }
    }
  }

  function bootForm(gate) {
    var parsed;
    try { parsed = JSON.parse(gate.getAttribute('data-dc-woo-gate')); } catch (e) { return; }
    if (!parsed || !parsed.productId) { return; }
    request(parsed.productId).then(function (data) {
      if (!data || !data.ok) { failClosed(gate); return; }
      if (parsed.display === 'variation') { syncVariation(gate, data); } else { syncSimple(gate, data); }
    });
  }

  function bootLoops() {
    var controls = document.querySelectorAll('.add_to_cart_button.product_type_simple[data-product_id]');
    var ids = [];
    var seen = {};
    for (var i = 0; i < controls.length; i++) {
      var productId = controls[i].getAttribute('data-product_id');
      if (!productId || seen[productId]) { continue; }
      seen[productId] = true;
      ids.push(productId);
    }
    requestBatch(ids).then(function (products) {
      for (var i = 0; i < ids.length; i++) {
        var data = products[ids[i]];
        if (!data || !data.ok || data.display !== 'simple') { continue; }
        var group = document.querySelectorAll('.add_to_cart_button.product_type_simple[data-product_id="' + ids[i] + '"]');
        for (var j = 0; j < group.length; j++) { syncLoopControl(group[j], data); }
      }
    });
  }

  function boot() {
    var gates = document.querySelectorAll('[data-dc-woo-gate]');
    for (var i = 0; i < gates.length; i++) { bootForm(gates[i]); }
    bootLoops();
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', boot);
  } else {
    boot();
  }
})();
JS;
    }
}
