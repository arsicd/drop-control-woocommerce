<?php

declare(strict_types=1);

namespace DropControl\Woo\WordPress;

use DropControl\Woo\Catalog\ItemRef;
use DropControl\Woo\Catalog\ItemResolver;
use DropControl\Woo\Config\ConfigOutcome;
use DropControl\Woo\Storefront\Decision;
use DropControl\Woo\Verification\AdmissionVerifier;
use DropControl\Woo\Verification\VerificationResult;

final class CartLineValidator
{
    public function __construct(
        private readonly ItemResolver $resolver = new ItemResolver(),
    ) {
    }

    public function validate(\WC_Cart $cart, ?int $currentOrderId): CartVerification
    {
        $config = Options::config();

        if ($config->status === ConfigOutcome::UNPAIRED) {
            return CartVerification::allowed([]);
        }

        $verifier = new AdmissionVerifier($config, Options::service());
        $claims = [];
        $seenTokenIds = [];

        foreach ($cart->get_cart() as $line) {
            if (!is_array($line)) {
                continue;
            }

            $admission = $line[Handoff::CART_ADMISSION_KEY] ?? null;

            if (is_array($admission)) {
                $outcome = $this->validateAdmittedLine($verifier, $line, $admission, $currentOrderId, $seenTokenIds);

                if (!$outcome->allowed) {
                    return $outcome;
                }

                if ($outcome->claims !== []) {
                    $claims[] = $outcome->claims[0];
                }

                continue;
            }

            $unadmitted = $this->validateUnadmittedLine($line);

            if (!$unadmitted->allowed) {
                return $unadmitted;
            }
        }

        return CartVerification::allowed($claims);
    }

    private function validateAdmittedLine(AdmissionVerifier $verifier, array $line, array $admission, ?int $currentOrderId, array &$seenTokenIds): CartVerification
    {
        $tokenId = is_string($admission['tokenId'] ?? null) ? $admission['tokenId'] : '';
        $token = is_string($admission['token'] ?? null) ? $admission['token'] : '';
        $itemRef = is_string($admission['itemRef'] ?? null) ? $admission['itemRef'] : '';
        $quantity = (int) ($line['quantity'] ?? 0);

        if ($tokenId === '' || $token === '' || $itemRef === '') {
            return CartVerification::refused('admission_invalid', __('A drop item in your cart is no longer valid. Please return to the drop lobby.', 'drop-control-woocommerce'));
        }

        if (isset($seenTokenIds[$tokenId])) {
            return CartVerification::refused('duplicate_token', __('The same drop admission cannot be used for more than one cart line.', 'drop-control-woocommerce'));
        }

        $seenTokenIds[$tokenId] = true;

        if ($this->resolver->resolve($itemRef) === null) {
            return CartVerification::refused('unresolved_item', __('A drop item in your cart is no longer available in this store.', 'drop-control-woocommerce'));
        }

        $result = $verifier->verify($token, $itemRef, $quantity);

        if ($result->ok && is_array($result->admission)) {
            if (!AdmissionStore::canClaimForOrder($tokenId, $currentOrderId)) {
                return CartVerification::refused('token_in_use', __('This drop admission has already been used by another order. Please return to the drop lobby.', 'drop-control-woocommerce'));
            }

            return CartVerification::allowed([[
                'tokenId' => $tokenId,
                'tenantId' => (string) ($result->admission['tenant'] ?? ''),
                'dropId' => (string) ($result->admission['drop'] ?? ''),
                'itemRef' => $itemRef,
                'quantity' => (int) ($result->admission['quantity'] ?? $quantity),
                'token' => $token,
            ]]);
        }

        if ($result->reason === VerificationResult::DROP_NOT_FOUND && $result->directBuyAllowed) {
            return CartVerification::allowed([]);
        }

        if (!$result->ok) {
            return CartVerification::refused(
                CartVerification::refusalReason((string) $result->reason),
                $this->admissionMessage((string) $result->reason),
            );
        }

        return CartVerification::refused('admission_invalid', __('A drop item in your cart could not be verified. Please return to the drop lobby.', 'drop-control-woocommerce'));
    }

    private function validateUnadmittedLine(array $line): CartVerification
    {
        $product = $line['data'] ?? null;

        if ($product instanceof \WC_Product && $this->customProductType($product)) {
            $decision = StorefrontGate::decision('');

            return $decision->allowed
                ? CartVerification::allowed([])
                : CartVerification::refused($this->unadmittedRefusalReason($decision), $this->unadmittedRefusalMessage($decision, $line));
        }

        $itemRef = $this->lineItemRef($line);

        if ($itemRef === null) {
            return CartVerification::refused('unresolved_item', __('A product in your cart is no longer available. Please remove it to continue.', 'drop-control-woocommerce'));
        }

        $decision = StorefrontGate::decision($itemRef);

        if ($decision->allowed) {
            return CartVerification::allowed([]);
        }

        return CartVerification::refused($this->unadmittedRefusalReason($decision), $this->unadmittedRefusalMessage($decision, $line));
    }

    private function customProductType(\WC_Product $product): bool
    {
        return $product->get_status() === 'publish'
            && !$product->is_type('simple')
            && !$product->is_type('variation');
    }

    private function unadmittedRefusalReason(Decision $decision): string
    {
        return match ($decision->reason) {
            Decision::PROTECTED => 'protected_in_cart',
            Decision::MISCONFIGURED => 'misconfigured',
            default => 'protection_unavailable',
        };
    }

    private function unadmittedRefusalMessage(Decision $decision, array $line): string
    {
        return match ($decision->reason) {
            Decision::PROTECTED => sprintf(
                __('"%s" is part of a Drop Control drop and can only be purchased through the drop lobby. Remove it from your cart to continue.', 'drop-control-woocommerce'),
                $this->lineName($line),
            ),
            Decision::MISCONFIGURED => __('This item cannot be purchased right now because store drop configuration is unavailable. Please try again later.', 'drop-control-woocommerce'),
            default => __('This item is temporarily unavailable. Please try again later.', 'drop-control-woocommerce'),
        };
    }

    private function lineItemRef(array $line): ?string
    {
        $product = $line['data'] ?? null;

        if (!$product instanceof \WC_Product) {
            return null;
        }

        if ($product->is_type('variation')) {
            $parentId = $product->get_parent_id();
            $itemRef = $parentId > 0 ? ItemRef::forVariation($parentId, $product->get_id()) : null;
        } else {
            $itemRef = ItemRef::forProduct($product->get_id());
        }

        if ($itemRef === null) {
            return null;
        }

        return $this->resolver->resolves($itemRef) ? $itemRef : null;
    }

    private function lineName(array $line): string
    {
        $product = $line['data'] ?? null;

        return $product instanceof \WC_Product ? $product->get_name() : __('This item', 'drop-control-woocommerce');
    }

    private function admissionMessage(string $reason): string
    {
        return match ($reason) {
            VerificationResult::QUANTITY_MISMATCH => __('The quantity of a drop item in your cart no longer matches your admission. Please return to the drop lobby.', 'drop-control-woocommerce'),
            VerificationResult::DROP_NOT_FOUND => __('This drop is no longer active, so the advertised product cannot be included in this order.', 'drop-control-woocommerce'),
            VerificationResult::VERIFIER_UNAVAILABLE, VerificationResult::VERIFIER_MISSING => __('Drop Control verification is temporarily unavailable. Please try again shortly.', 'drop-control-woocommerce'),
            VerificationResult::MISCONFIGURED, VerificationResult::UNPAIRED => __('Store drop configuration is unavailable, so drop items cannot be purchased right now.', 'drop-control-woocommerce'),
            default => __('A drop admission in your cart could not be verified. Please return to the drop lobby.', 'drop-control-woocommerce'),
        };
    }
}
