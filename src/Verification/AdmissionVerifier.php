<?php

declare(strict_types=1);

namespace DropControl\Woo\Verification;

use DropControl\Woo\Config\ConfigOutcome;
use DropControl\Woo\Protection\ProtectionService;
use DropControl\Woo\Protection\ProtectionSnapshot;
use DropControl\Woo\Protocol\Admission;
use DropControl\Woo\Storefront\DirectPurchase;

final class AdmissionVerifier
{
    public function __construct(
        private readonly ConfigOutcome $config,
        private readonly ?ProtectionService $protection,
    ) {
    }

    public function verify(string $token, ?string $expectedItemRef = null, ?int $expectedQuantity = null): VerificationResult
    {
        if ($this->config->status === ConfigOutcome::UNPAIRED) {
            return VerificationResult::rejected(
                VerificationResult::UNPAIRED,
                'this storefront is not paired with drop-control',
            );
        }

        if (!$this->config->paired() || $this->config->config === null || $this->protection === null) {
            return VerificationResult::rejected(
                VerificationResult::MISCONFIGURED,
                $this->config->error ?? 'drop-control configuration is invalid',
            );
        }

        $unverified = Admission::decodeUnverified($token);

        if ($unverified === null) {
            $structural = Admission::verify($token, '');
            $reason = $structural['ok'] ? Admission::MALFORMED : $structural['reason'];

            return VerificationResult::rejected($reason, 'admission token is invalid');
        }

        if ($unverified['tenant'] !== $this->config->config->tenantId) {
            return VerificationResult::rejected(
                VerificationResult::WRONG_TENANT,
                'admission token belongs to a different tenant',
            );
        }

        $dropItem = $this->locateDrop($this->protection->current(), $unverified['drop']);

        if ($dropItem === null) {
            $refreshed = $this->protection->read(true);

            if ($refreshed->kind === ProtectionSnapshot::UNAVAILABLE) {
                if ($refreshed->reason === 'unknown_tenant') {
                    return VerificationResult::rejected(
                        VerificationResult::DROP_NOT_FOUND,
                        'this drop is not active for your tenant',
                        $unverified['itemRef'],
                        $unverified['quantity'],
                        false,
                    );
                }

                return VerificationResult::rejected(
                    VerificationResult::VERIFIER_UNAVAILABLE,
                    'drop-control could not be reached to load verification material',
                );
            }

            $dropItem = $this->locateDrop($refreshed, $unverified['drop']);

            if ($dropItem === null) {
                if ($refreshed->kind === ProtectionSnapshot::STALE) {
                    return VerificationResult::rejected(
                        VerificationResult::VERIFIER_UNAVAILABLE,
                        'drop-control could not be reached to refresh verification material',
                    );
                }

                $directBuyAllowed = $this->canFallBackToDirectBuy(
                    $refreshed,
                    $unverified['itemRef'],
                    $unverified['quantity'],
                    $expectedItemRef,
                    $expectedQuantity,
                );

                return VerificationResult::rejected(
                    VerificationResult::DROP_NOT_FOUND,
                    'this drop is not currently protected',
                    $unverified['itemRef'],
                    $unverified['quantity'],
                    $directBuyAllowed,
                );
            }
        }

        $verification = $dropItem['verification'] ?? null;

        if (!is_array($verification) || !isset($verification['publicKey']) || !is_string($verification['publicKey']) || !is_array($verification['items'] ?? null)) {
            return VerificationResult::rejected(
                VerificationResult::VERIFIER_MISSING,
                'no verification material is published for this drop',
            );
        }

        $verified = Admission::verify($token, $verification['publicKey']);

        if (!$verified['ok']) {
            return VerificationResult::rejected(
                $verified['reason'],
                'admission signature verification failed',
            );
        }

        $fields = $verified['fields'];

        if ($fields['tenant'] !== $this->config->config->tenantId) {
            return VerificationResult::rejected(
                VerificationResult::WRONG_TENANT,
                'admission token belongs to a different tenant',
            );
        }

        if (!isset($verification['items'][$fields['itemRef']]) || !is_string($verification['items'][$fields['itemRef']])) {
            return VerificationResult::rejected(
                VerificationResult::ITEM_NOT_IN_DROP,
                'admitted item is not part of this drop',
            );
        }

        if ($expectedItemRef !== null && $fields['itemRef'] !== $expectedItemRef) {
            return VerificationResult::rejected(
                VerificationResult::ITEM_MISMATCH,
                'admission is for a different item',
            );
        }

        if ($expectedQuantity !== null && $fields['quantity'] !== $expectedQuantity) {
            return VerificationResult::rejected(
                VerificationResult::QUANTITY_MISMATCH,
                'admission quantity does not match checkout quantity',
            );
        }

        return VerificationResult::verified($fields, $dropItem);
    }

    private function locateDrop(ProtectionSnapshot $snapshot, string $dropId): ?array
    {
        if ($snapshot->kind !== ProtectionSnapshot::READY && $snapshot->kind !== ProtectionSnapshot::STALE) {
            return null;
        }

        foreach ($snapshot->items as $item) {
            if (is_array($item) && ($item['drop'] ?? null) === $dropId) {
                return $item;
            }
        }

        return null;
    }

    private function canFallBackToDirectBuy(
        ProtectionSnapshot $snapshot,
        string $itemRef,
        int $quantity,
        ?string $expectedItemRef,
        ?int $expectedQuantity,
    ): bool {
        if ($expectedItemRef !== null && $itemRef !== $expectedItemRef) {
            return false;
        }

        if ($expectedQuantity !== null && $quantity !== $expectedQuantity) {
            return false;
        }

        return DirectPurchase::decide($this->config, $snapshot, $itemRef)->allowed;
    }
}
