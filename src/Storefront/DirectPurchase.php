<?php

declare(strict_types=1);

namespace DropControl\Woo\Storefront;

use DropControl\Woo\Config\ConfigOutcome;
use DropControl\Woo\Protection\ProtectionSnapshot;

final class DirectPurchase
{
    public static function decide(ConfigOutcome $config, ?ProtectionSnapshot $snapshot, string $itemRef): Decision
    {
        if ($config->status === ConfigOutcome::UNPAIRED) {
            return Decision::allowed($itemRef, Decision::UNPAIRED);
        }

        if (!$config->paired()) {
            return Decision::refused($itemRef, Decision::MISCONFIGURED);
        }

        if ($snapshot === null || $snapshot->kind === ProtectionSnapshot::UNAVAILABLE) {
            return Decision::refused($itemRef, Decision::UNAVAILABLE);
        }

        $item = $snapshot->item($itemRef);

        if ($item !== null) {
            return Decision::refused($itemRef, Decision::PROTECTED, $item);
        }

        if ($snapshot->kind === ProtectionSnapshot::STALE) {
            return Decision::refused($itemRef, Decision::UNAVAILABLE);
        }

        return Decision::allowed($itemRef, Decision::UNPROTECTED);
    }
}
