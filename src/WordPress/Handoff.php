<?php

declare(strict_types=1);

namespace DropControl\Woo\WordPress;

use DropControl\Woo\Catalog\ItemResolver;
use DropControl\Woo\Verification\AdmissionVerifier;
use DropControl\Woo\Verification\VerificationResult;

final class Handoff
{
    public const QUERY_VAR = 'dc_handoff';
    public const AJAX_ACTION = 'dc_woo_handoff';
    public const CART_ADMISSION_KEY = '_dc_admission';

    private static bool $registered = false;

    public static function register(): void
    {
        if (self::$registered) {
            return;
        }

        self::$registered = true;

        add_filter('query_vars', [self::class, 'registerQueryVar']);
        add_action('template_redirect', [self::class, 'maybeRenderPage'], 0);
        add_action('wc_ajax_' . self::AJAX_ACTION, [self::class, 'ajaxHandoff']);
    }

    public static function isRegistered(): bool
    {
        return self::$registered;
    }

    public static function returnUrl(): string
    {
        return add_query_arg(self::QUERY_VAR, '1', home_url('/'));
    }

    public static function registerQueryVar(array $vars): array
    {
        $vars[] = self::QUERY_VAR;

        return $vars;
    }

    public static function maybeRenderPage(): void
    {
        if (!self::isHandoffRequest()) {
            return;
        }

        if (!defined('DONOTCACHEPAGE')) {
            define('DONOTCACHEPAGE', true);
        }

        status_header(200);
        nocache_headers();
        header('Content-Type: text/html; charset=utf-8');
        header('X-Robots-Tag: noindex, nofollow');
        header('Referrer-Policy: no-referrer');
        header('X-Frame-Options: DENY');

        echo self::renderHtml();
        exit;
    }

    public static function ajaxHandoff(): void
    {
        if (!defined('DONOTCACHEPAGE')) {
            define('DONOTCACHEPAGE', true);
        }

        nocache_headers();
        header('X-Robots-Tag: noindex, nofollow');
        header('Referrer-Policy: no-referrer');

        if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? '')) !== 'POST') {
            wp_send_json(['ok' => false, 'reason' => 'method_not_allowed', 'message' => __('Method not allowed.', 'drop-control-woocommerce')], 405);
        }

        if (!self::hasJsonContentType() || !self::hasHandoffHeader()) {
            wp_send_json(['ok' => false, 'reason' => 'invalid_request', 'message' => __('Invalid hand-off request.', 'drop-control-woocommerce')], 400);
        }

        $rawBody = file_get_contents('php://input');
        $body = is_string($rawBody) ? json_decode($rawBody, true) : null;
        $token = is_array($body) && is_string($body['token'] ?? null) ? trim($body['token']) : '';

        if ($token === '' || !str_starts_with($token, 'dct1.')) {
            wp_send_json([
                'ok' => false,
                'reason' => 'missing_token',
                'message' => __('No valid admission token was received. Return to the drop lobby and click checkout again.', 'drop-control-woocommerce'),
            ], 400);
        }

        $outcome = self::processToken($token);

        wp_send_json($outcome['body'], $outcome['status']);
    }

    public static function processToken(string $token): array
    {
        $verifier = new AdmissionVerifier(Options::config(), Options::service());
        $result = $verifier->verify($token);

        if ($result->ok && $result->admission !== null) {
            return self::admitVerified($token, $result->admission);
        }

        if (
            $result->reason === VerificationResult::DROP_NOT_FOUND
            && $result->directBuyAllowed
            && $result->unverifiedItemRef !== null
            && $result->unverifiedQuantity !== null
        ) {
            return self::addUnprotectedFallback($result->unverifiedItemRef, $result->unverifiedQuantity);
        }

        return [
            'status' => self::statusForReason((string) $result->reason),
            'body' => [
                'ok' => false,
                'reason' => $result->reason ?? 'invalid_admission',
                'message' => self::messageForReason((string) $result->reason),
            ],
        ];
    }

    private static function admitVerified(string $token, array $admission): array
    {
        $resolved = (new ItemResolver())->resolve($admission['itemRef']);

        if ($resolved === null) {
            return [
                'status' => 422,
                'body' => [
                    'ok' => false,
                    'reason' => 'unresolved_item',
                    'message' => __('This drop item is not available in this store right now.', 'drop-control-woocommerce'),
                ],
            ];
        }

        if (!self::ensureCartLoaded()) {
            return [
                'status' => 500,
                'body' => [
                    'ok' => false,
                    'reason' => 'cart_unavailable',
                    'message' => __('Unable to prepare your cart. Please try again.', 'drop-control-woocommerce'),
                ],
            ];
        }

        $cart = WC()->cart;
        $existingKey = self::findCartKeyByTokenId($cart, $admission['tokenId']);

        if ($existingKey !== null) {
            $existing = $cart->get_cart_item($existingKey);
            $currentQty = is_array($existing) ? (int) ($existing['quantity'] ?? 0) : 0;

            if ($currentQty !== $admission['quantity']) {
                $cart->set_quantity($existingKey, $admission['quantity'], true);
            }

            self::persistCartSession();

            return [
                'status' => 200,
                'body' => [
                    'ok' => true,
                    'redirectUrl' => wc_get_checkout_url(),
                    'reused' => true,
                ],
            ];
        }

        $cartItemData = [
            self::CART_ADMISSION_KEY => [
                'token' => $token,
                'tokenId' => $admission['tokenId'],
                'drop' => $admission['drop'],
                'itemRef' => $admission['itemRef'],
                'quantity' => $admission['quantity'],
                'issuedAt' => $admission['issuedAt'],
            ],
        ];

        return self::insertIntoCart($resolved, $admission['itemRef'], $admission['quantity'], $cartItemData, true);
    }

    private static function addUnprotectedFallback(string $itemRef, int $quantity): array
    {
        $resolved = (new ItemResolver())->resolve($itemRef);

        if ($resolved === null) {
            return [
                'status' => 422,
                'body' => [
                    'ok' => false,
                    'reason' => 'unresolved_item',
                    'message' => __('This item is not available in this store right now.', 'drop-control-woocommerce'),
                ],
            ];
        }

        if (!self::ensureCartLoaded()) {
            return [
                'status' => 500,
                'body' => [
                    'ok' => false,
                    'reason' => 'cart_unavailable',
                    'message' => __('Unable to prepare your cart. Please try again.', 'drop-control-woocommerce'),
                ],
            ];
        }

        return self::insertIntoCart($resolved, $itemRef, $quantity, [], false);
    }

    private static function insertIntoCart(array $resolved, string $itemRef, int $quantity, array $cartItemData, bool $useHandoffExemption): array
    {
        $add = static function () use ($resolved, $quantity, $cartItemData) {
            $passed = (bool) apply_filters(
                'woocommerce_add_to_cart_validation',
                true,
                $resolved['productId'],
                $quantity,
                $resolved['variationId'],
                $resolved['attributes'],
                $cartItemData,
            );

            if (!$passed) {
                wc_add_notice(__('This item cannot be added to your cart right now.', 'drop-control-woocommerce'), 'error');

                return false;
            }

            return WC()->cart->add_to_cart(
                $resolved['productId'],
                $quantity,
                $resolved['variationId'],
                $resolved['attributes'],
                $cartItemData,
            );
        };

        $added = $useHandoffExemption
            ? StorefrontGate::withAuthorizedHandoff($itemRef, $add)
            : $add();

        if (!is_string($added) || $added === '') {
            $detail = self::consumeErrorNotice();

            return [
                'status' => 409,
                'body' => [
                    'ok' => false,
                    'reason' => 'cart_add_failed',
                    'message' => $detail !== '' ? $detail : __('This item could not be added to your cart right now.', 'drop-control-woocommerce'),
                ],
            ];
        }

        wc_clear_notices();
        self::persistCartSession();

        return [
            'status' => 200,
            'body' => [
                'ok' => true,
                'redirectUrl' => wc_get_checkout_url(),
                'reused' => false,
            ],
        ];
    }

    private static function findCartKeyByTokenId(\WC_Cart $cart, string $tokenId): ?string
    {
        foreach ($cart->get_cart() as $key => $item) {
            $admission = $item[self::CART_ADMISSION_KEY] ?? null;

            if (is_array($admission) && ($admission['tokenId'] ?? null) === $tokenId) {
                return (string) $key;
            }
        }

        return null;
    }

    private static function ensureCartLoaded(): bool
    {
        if (!function_exists('WC')) {
            return false;
        }

        if (WC()->cart === null && function_exists('wc_load_cart')) {
            wc_load_cart();
        }

        if (WC()->session !== null && !WC()->session->has_session()) {
            WC()->session->set_customer_session_cookie(true);
        }

        return WC()->cart !== null;
    }

    private static function persistCartSession(): void
    {
        if (!function_exists('WC')) {
            return;
        }

        if (WC()->cart !== null) {
            WC()->cart->calculate_totals();
            WC()->cart->set_session();
        }

        if (WC()->session !== null) {
            WC()->session->set_customer_session_cookie(true);
            WC()->session->save_data();
        }
    }

    private static function consumeErrorNotice(): string
    {
        if (!function_exists('wc_get_notices')) {
            return '';
        }

        $errors = wc_get_notices('error');
        wc_clear_notices();

        if (!is_array($errors) || $errors === []) {
            return '';
        }

        $first = $errors[0];
        $raw = is_array($first) ? (string) ($first['notice'] ?? '') : (string) $first;

        return trim(wp_strip_all_tags($raw));
    }

    private static function isHandoffRequest(): bool
    {
        $queryVar = get_query_var(self::QUERY_VAR, '');

        if ($queryVar === '1' || $queryVar === 1) {
            return true;
        }

        return isset($_GET[self::QUERY_VAR]) && (string) wp_unslash((string) $_GET[self::QUERY_VAR]) === '1';
    }

    private static function hasJsonContentType(): bool
    {
        $contentType = (string) ($_SERVER['CONTENT_TYPE'] ?? $_SERVER['HTTP_CONTENT_TYPE'] ?? '');
        $mediaType = strtolower(trim(explode(';', $contentType, 2)[0]));

        return $mediaType === 'application/json';
    }

    private static function hasHandoffHeader(): bool
    {
        return trim((string) ($_SERVER['HTTP_X_DC_HANDOFF'] ?? '')) === '1';
    }

    private static function statusForReason(string $reason): int
    {
        return match ($reason) {
            VerificationResult::VERIFIER_UNAVAILABLE, VerificationResult::MISCONFIGURED => 503,
            VerificationResult::DROP_NOT_FOUND, VerificationResult::VERIFIER_MISSING => 409,
            default => 403,
        };
    }

    private static function messageForReason(string $reason): string
    {
        return match ($reason) {
            VerificationResult::VERIFIER_UNAVAILABLE => __('Drop Control verification is temporarily unavailable. Please try again shortly from the drop lobby.', 'drop-control-woocommerce'),
            VerificationResult::MISCONFIGURED => __('Store drop configuration is currently unavailable. Please try again later.', 'drop-control-woocommerce'),
            VerificationResult::DROP_NOT_FOUND => __('This drop is no longer active. Please visit the store directly.', 'drop-control-woocommerce'),
            VerificationResult::UNPAIRED => __('Drop Control is not active on this store.', 'drop-control-woocommerce'),
            default => __('Your admission could not be verified. Return to the drop lobby and try checkout again.', 'drop-control-woocommerce'),
        };
    }

    private static function renderHtml(): string
    {
        $title = __('Drop Control Checkout Hand-off', 'drop-control-woocommerce');
        $shopUrl = function_exists('wc_get_page_permalink') ? wc_get_page_permalink('shop') : home_url('/');
        $shopUrl = is_string($shopUrl) && $shopUrl !== '' ? $shopUrl : home_url('/');

        $config = wp_json_encode([
            'endpoint' => \WC_AJAX::get_endpoint(self::AJAX_ACTION),
            'verifying' => __('Verifying your drop admission…', 'drop-control-woocommerce'),
            'redirecting' => __('Admission verified. Taking you to checkout…', 'drop-control-woocommerce'),
            'missing' => __('No admission token was found in this link. Return to the drop lobby and use the checkout button again.', 'drop-control-woocommerce'),
            'failed' => __('We could not complete checkout hand-off. Please return to the drop lobby and try again.', 'drop-control-woocommerce'),
            'shopLabel' => __('Return to store', 'drop-control-woocommerce'),
            'shopUrl' => $shopUrl,
        ], JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP);

        $script = str_replace('__DC_HANDOFF__', (string) $config, self::pageScript());

        return '<!doctype html><html ' . get_language_attributes() . '><head>'
            . '<meta charset="' . esc_attr((string) get_bloginfo('charset')) . '">'
            . '<meta name="viewport" content="width=device-width,initial-scale=1">'
            . '<meta name="robots" content="noindex,nofollow">'
            . '<title>' . esc_html($title) . '</title>'
            . '<style>body{font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,sans-serif;background:#f6f7f7;color:#1d2327;margin:0;padding:48px 16px}'
            . '.dc-card{max-width:480px;margin:0 auto;background:#fff;border:1px solid #dcdcde;border-radius:8px;padding:28px;box-shadow:0 1px 2px rgba(0,0,0,.04)}'
            . '.dc-card h1{font-size:20px;margin:0 0 12px}.dc-status{margin:0;line-height:1.5}'
            . '.dc-error{color:#b32d2e}.dc-action{margin-top:18px;display:none}'
            . '.dc-action a{display:inline-block;padding:8px 14px;background:#2271b1;color:#fff;text-decoration:none;border-radius:4px}</style>'
            . '</head><body><main class="dc-card"><h1>' . esc_html($title) . '</h1>'
            . '<p id="dc-handoff-status" class="dc-status">' . esc_html__('Preparing your drop admission…', 'drop-control-woocommerce') . '</p>'
            . '<noscript><p class="dc-status dc-error">' . esc_html__('JavaScript is required to complete drop checkout hand-off.', 'drop-control-woocommerce') . '</p></noscript>'
            . '<div id="dc-handoff-action" class="dc-action"></div>'
            . '</main><script>' . $script . '</script></body></html>';
    }

    private static function pageScript(): string
    {
        return <<<'JS'
(function () {
  var cfg = __DC_HANDOFF__;
  var statusEl = document.getElementById('dc-handoff-status');
  var actionEl = document.getElementById('dc-handoff-action');

  function showError(message) {
    if (statusEl) {
      statusEl.textContent = message || cfg.failed;
      statusEl.className = 'dc-status dc-error';
    }
    if (actionEl) {
      while (actionEl.firstChild) { actionEl.removeChild(actionEl.firstChild); }
      var link = document.createElement('a');
      link.href = cfg.shopUrl;
      link.textContent = cfg.shopLabel;
      actionEl.appendChild(link);
      actionEl.style.display = 'block';
    }
  }

  var hash = window.location.hash ? window.location.hash.slice(1) : '';
  var params = new URLSearchParams(hash);
  var token = (params.get('token') || '').trim();

  if (window.location.hash) {
    try {
      window.history.replaceState(null, '', window.location.pathname + window.location.search);
    } catch (e) {}
  }

  if (!token || token.indexOf('dct1.') !== 0) {
    showError(cfg.missing);
    return;
  }

  if (statusEl) {
    statusEl.textContent = cfg.verifying;
  }

  fetch(cfg.endpoint, {
    method: 'POST',
    credentials: 'same-origin',
    headers: {
      'Content-Type': 'application/json',
      'Accept': 'application/json',
      'X-DC-Handoff': '1'
    },
    body: JSON.stringify({ token: token })
  }).then(function (response) {
    return response.json().catch(function () { return null; }).then(function (data) {
      return { ok: response.ok, data: data };
    });
  }).then(function (result) {
    if (result.ok && result.data && result.data.ok && typeof result.data.redirectUrl === 'string' && /^https?:\/\//i.test(result.data.redirectUrl)) {
      if (statusEl) {
        statusEl.textContent = cfg.redirecting;
      }
      window.location.replace(result.data.redirectUrl);
      return;
    }
    showError(result.data && result.data.message ? result.data.message : cfg.failed);
  }).catch(function () {
    showError(cfg.failed);
  });
})();
JS;
    }
}
