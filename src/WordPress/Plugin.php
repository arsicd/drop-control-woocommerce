<?php

declare(strict_types=1);

namespace DropControl\Woo\WordPress;

final class Plugin
{
    private static bool $booted = false;

    public static function init(): void
    {
        if (self::$booted) {
            return;
        }

        self::$booted = true;

        if (!Options::installed()) {
            Options::install();
        }

        AdmissionStore::ensureInstalled();

        Settings::register();
        Diagnostics::register();
        ItemRefBadges::register();
        StorefrontGate::register();
        Handoff::register();
        CartLock::register();
        CheckoutGate::register();
        SettlementOutbox::register();
        Privacy::register();
    }

    public static function activate(): void
    {
        if (!Options::installed()) {
            Options::install();
        }

        AdmissionStore::install();

        $kicked = self::kickPendingSettlement();

        if (did_action('init') || doing_action('init')) {
            SettlementOutbox::ensureSweep();

            if ($kicked) {
                SettlementOutbox::enqueueDispatch();
            }
        }
    }

    public static function deactivate(): void
    {
        SettlementOutbox::unscheduleAll();
        SettlementOutbox::clearHeartbeat();
        Options::clearProtection();
    }

    private static function kickPendingSettlement(): bool
    {
        if (!AdmissionStore::isInstalled()) {
            return false;
        }

        return AdmissionStore::settlementCounts()[AdmissionStore::SETTLEMENT_PENDING] > 0;
    }
}
