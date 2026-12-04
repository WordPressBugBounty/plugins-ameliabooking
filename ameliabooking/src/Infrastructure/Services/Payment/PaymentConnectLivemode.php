<?php

/**
 * @copyright © Melograno Ventures. All rights reserved.
 * @licence   See LICENCE.md for license details.
 */

namespace AmeliaBooking\Infrastructure\Services\Payment;

/**
 * Normalizes live/test mode flags from payment-connect OAuth callbacks and auth-url requests.
 */
class PaymentConnectLivemode
{
    /**
     * @param mixed $livemode
     *
     * @return bool
     */
    public static function isLiveMode($livemode): bool
    {
        return $livemode === true || $livemode === 1 || $livemode === '1' || $livemode === 'true';
    }

    /**
     * @param mixed $livemode
     *
     * @return bool
     */
    public static function isTestModeFromLivemode($livemode): bool
    {
        return !self::isLiveMode($livemode);
    }

    /**
     * @param mixed $testModeField
     *
     * @return bool|null Null when the request did not specify a mode.
     */
    public static function parseTestModeFromRequestField($testModeField): ?bool
    {
        if ($testModeField === null) {
            return null;
        }

        return !($testModeField === false || $testModeField === 0 || $testModeField === '0' || $testModeField === 'false');
    }
}
