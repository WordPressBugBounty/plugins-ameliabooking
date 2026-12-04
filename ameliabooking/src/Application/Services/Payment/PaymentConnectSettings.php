<?php

/**
 * @copyright © Melograno Ventures. All rights reserved.
 * @licence   See LICENCE.md for license details.
 */

namespace AmeliaBooking\Application\Services\Payment;

use AmeliaBooking\Infrastructure\Services\Payment\PaymentConnectLivemode;

class PaymentConnectSettings
{
    private const GATEWAYS = ['stripe', 'mollie'];

    /**
     * @param array<string, mixed> $settings
     *
     * @return array<string, mixed>
     */
    public static function forResponse(array $settings): array
    {
        foreach (self::GATEWAYS as $gateway) {
            if (!isset($settings['payments'][$gateway]) || !is_array($settings['payments'][$gateway])) {
                continue;
            }

            $gatewaySettings = $settings['payments'][$gateway];
            $accessToken       = is_array($gatewaySettings['accessToken'] ?? null)
                ? $gatewaySettings['accessToken']
                : null;
            $isConnected       = !empty($accessToken['access_token']);

            $settings['payments'][$gateway]['isConnected'] = $isConnected;

            if ($gateway === 'mollie') {
                $settings['payments'][$gateway]['pendingProfileVerification'] =
                    self::isMolliePendingProfileVerification($gatewaySettings, $accessToken, $isConnected);
            }

            $settings['payments'][$gateway]['accessToken'] = null;
        }

        return $settings;
    }

    /**
     * @param array<string, mixed> $settingsFields
     * @param array<string, mixed> $savedPayments
     *
     * @return array<string, mixed>
     */
    public static function forSave(array $settingsFields, array $savedPayments): array
    {
        foreach (self::GATEWAYS as $gateway) {
            if (!isset($settingsFields['payments'][$gateway]) || !is_array($settingsFields['payments'][$gateway])) {
                continue;
            }

            $settingsFields['payments'][$gateway]['accessToken'] = $savedPayments[$gateway]['accessToken'] ?? null;

            unset($settingsFields['payments'][$gateway]['isConnected']);

            if ($gateway === 'mollie') {
                unset($settingsFields['payments'][$gateway]['pendingProfileVerification']);
            }
        }

        return $settingsFields;
    }

    /**
     * @param array<string, mixed>      $mollieSettings
     * @param array<string, mixed>|null $accessToken
     * @param bool                      $isConnected
     *
     * @return bool
     */
    private static function isMolliePendingProfileVerification(
        array $mollieSettings,
        ?array $accessToken,
        bool $isConnected
    ): bool {
        if (!$isConnected || $accessToken === null) {
            return false;
        }

        if (!empty($mollieSettings['testMode'])) {
            return false;
        }

        if (!PaymentConnectLivemode::isLiveMode($accessToken['livemode'] ?? false)) {
            return false;
        }

        $profileId = $accessToken['profile_id'] ?? null;

        return $profileId === null || $profileId === '';
    }
}
