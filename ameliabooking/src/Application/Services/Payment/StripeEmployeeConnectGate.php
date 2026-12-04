<?php

/**
 * @copyright © Melograno Ventures. All rights reserved.
 * @licence   See LICENCE.md for license details.
 */

namespace AmeliaBooking\Application\Services\Payment;

use AmeliaBooking\Application\Common\Exceptions\AccessDeniedException;

/**
 * Employee Stripe Connect relies on platform Connect APIs (Account::all, Account::create, transfers).
 * Merchant OAuth credentials are not used for those APIs in Amelia today.
 */
final class StripeEmployeeConnectGate
{
    /**
     * @param array<string, mixed> $stripeSettings
     */
    public static function isMerchantOAuthConnected(array $stripeSettings): bool
    {
        return !empty($stripeSettings['accessToken']['access_token']);
    }

    /**
     * @param array<string, mixed> $stripeSettings
     */
    public static function isEmployeeConnectAvailable(array $stripeSettings): bool
    {
        return !self::isMerchantOAuthConnected($stripeSettings);
    }

    /**
     * @param array<string, mixed> $stripeSettings
     *
     * @throws AccessDeniedException
     */
    public static function assertEmployeeConnectPlatformApisAllowed(array $stripeSettings): void
    {
        if (self::isEmployeeConnectAvailable($stripeSettings)) {
            return;
        }

        throw new AccessDeniedException(
            __('Employee Stripe Connect is currently unavailable with the new connection method.', 'wpamelia')
        );
    }

    /**
     * @param array<string, mixed> $transfers
     */
    public static function transfersHaveSplitTargets(array $transfers): bool
    {
        return !empty($transfers['accounts']) && is_array($transfers['accounts']);
    }

    /**
     * Fail before Stripe charge / payment-link creation when a split would apply under merchant OAuth.
     *
     * @param array<string, mixed> $stripeSettings
     * @param bool                 $hasSplitTargets
     *
     * @throws StripeEmployeeConnectCheckoutBlockedException
     */
    public static function assertCheckoutEmployeeSplitAllowed(array $stripeSettings, bool $hasSplitTargets): void
    {
        if (!$hasSplitTargets || !self::isMerchantOAuthConnected($stripeSettings)) {
            return;
        }

        throw new StripeEmployeeConnectCheckoutBlockedException(
            __('Employee Stripe Connect is currently unavailable with the new connection method.', 'wpamelia')
        );
    }
}
