<?php

/**
 * @copyright © Melograno Ventures. All rights reserved.
 * @licence   See LICENCE.md for license details.
 */

namespace AmeliaBooking\Application\Services\Settings;

class SecretSettings
{
    private const MASK_START = "\u{2022}\u{2022}\u{2022}\u{2022}\u{2022}\u{2022}\u{2022}\u{2022}";

    public const MASK = self::MASK_START . "\u{2022}\u{2022}\u{2022}\u{2022}";

    private const MASK_PATTERN = '/^\x{2022}{8}.{4}$/u';

    private const SHOWN_END_PATTERN = '/^[\x21-\x7E]{20,}$/';

    private const KEY_PATHS = [
        ['payments', 'stripe', 'liveSecretKey'],
        ['payments', 'stripe', 'testSecretKey'],
        ['payments', 'payPal', 'liveApiSecret'],
        ['payments', 'payPal', 'testApiSecret'],
        ['payments', 'razorpay', 'liveKeySecret'],
        ['payments', 'razorpay', 'testKeySecret'],
        ['payments', 'mollie', 'liveApiKey'],
        ['payments', 'mollie', 'testApiKey'],
        ['payments', 'barion', 'livePOSKey'],
        ['payments', 'barion', 'sandboxPOSKey'],
        ['googleCalendar', 'clientSecret'],
        ['outlookCalendar', 'clientSecret'],
        ['zoom', 'clientSecret'],
        ['notifications', 'whatsAppAccessToken'],
        ['notifications', 'mailgunApiKey'],
        ['socialLogin', 'facebookAppSecret'],
        ['lessonSpace', 'apiKey'],
        ['general', 'googleRecaptcha', 'secret'],
    ];

    private const SECRET_PATHS = [
        ['payments', 'stripe', 'liveWebhookSecret'],
        ['payments', 'stripe', 'testWebhookSecret'],
        ['payments', 'stripe', 'liveConnectWebhookSecret'],
        ['payments', 'stripe', 'testConnectWebhookSecret'],
        ['googleCalendar', 'accessToken'],
        ['outlookCalendar', 'accessToken'],
        ['outlookCalendar', 'token'],
        ['zoom', 'apiSecret'],
        ['zoom', 'accessToken'],
        ['appleCalendar', 'clientSecret'],
        ['mailchimp', 'accessToken'],
        ['notifications', 'smtpPassword'],
        ['notifications', 'smsApiToken'],
        ['notifications', 'token'],
        ['roles', 'customerCabinet', 'headerJwtSecret'],
        ['roles', 'customerCabinet', 'urlJwtSecret'],
        ['roles', 'providerCabinet', 'headerJwtSecret'],
        ['roles', 'providerCabinet', 'urlJwtSecret'],
        ['roles', 'urlAttachment', 'headerJwtSecret'],
        ['roles', 'urlAttachment', 'urlJwtSecret'],
        ['activation', 'cronKey'],
        ['activation', 'middlewareSecret'],
    ];

    private const PROVIDER_CALENDARS = ['googleCalendar', 'outlookCalendar'];

    /**
     * @param array<string, mixed> $settings
     *
     * @return array<string, mixed>
     */
    public static function forResponse(array $settings): array
    {
        foreach (self::KEY_PATHS as $path) {
            if (self::has($settings, $path)) {
                self::set($settings, $path, self::mask(self::get($settings, $path), true));
            }
        }

        foreach (self::SECRET_PATHS as $path) {
            if (self::has($settings, $path)) {
                self::set($settings, $path, self::mask(self::get($settings, $path)));
            }
        }

        return $settings;
    }

    /**
     * @param array<string, mixed> $settingsFields
     * @param array<string, mixed> $savedSettings
     *
     * @return array<string, mixed>
     */
    public static function forSave(array $settingsFields, array $savedSettings): array
    {
        foreach (array_merge(self::KEY_PATHS, self::SECRET_PATHS) as $path) {
            if (self::has($settingsFields, $path)) {
                self::set(
                    $settingsFields,
                    $path,
                    self::resolve(self::get($settingsFields, $path), self::get($savedSettings, $path))
                );
            }
        }

        return $settingsFields;
    }

    /**
     * @param array<string, mixed>|null $provider
     *
     * @return array<string, mixed>|null
     */
    public static function forProviderResponse(?array $provider): ?array
    {
        if (isset($provider['employeeAppleCalendar']) && is_array($provider['employeeAppleCalendar'])) {
            $provider['employeeAppleCalendar']['appSpecificPassword'] =
                self::mask($provider['employeeAppleCalendar']['appSpecificPassword'] ?? null);
        }

        foreach (self::PROVIDER_CALENDARS as $calendar) {
            if (!isset($provider[$calendar]) || !is_array($provider[$calendar])) {
                continue;
            }

            if (array_key_exists('token', $provider[$calendar])) {
                $provider[$calendar]['token'] = self::mask($provider[$calendar]['token']);
            }

            if (isset($provider[$calendar]['accounts']) && is_array($provider[$calendar]['accounts'])) {
                foreach ($provider[$calendar]['accounts'] as $index => $account) {
                    if (is_array($account) && array_key_exists('token', $account)) {
                        $provider[$calendar]['accounts'][$index]['token'] = self::mask($account['token']);
                    }
                }
            }
        }

        return $provider;
    }

    /**
     * @param array<string, mixed>             $calendar
     * @param array<int, array<string, mixed>> $accounts
     *
     * @return array<string, mixed>
     */
    public static function withStoredCalendarToken(array $calendar, array $accounts): array
    {
        if (!self::isMask($calendar['token'] ?? null)) {
            return $calendar;
        }

        $calendar['token'] = null;

        foreach ($accounts as $account) {
            if (isset($account['id'], $calendar['id']) && (string)$account['id'] === (string)$calendar['id']) {
                $calendar['token'] = $account['token'] ?? null;

                break;
            }
        }

        return $calendar;
    }

    /**
     * @param mixed $value
     *
     * @return mixed
     */
    public static function mask($value, bool $showEnd = false)
    {
        if ($value === null || $value === '' || $value === false || $value === []) {
            return $value;
        }

        if (!is_scalar($value) && !is_array($value)) {
            return $value;
        }

        if ($showEnd && is_string($value) && preg_match(self::SHOWN_END_PATTERN, $value) === 1) {
            return self::MASK_START . substr($value, -4);
        }

        return self::MASK;
    }

    /**
     * @param mixed $value
     */
    public static function isMask($value): bool
    {
        return is_string($value) && preg_match(self::MASK_PATTERN, trim($value)) === 1;
    }

    /**
     * @param mixed $submitted
     * @param mixed $stored
     *
     * @return mixed
     */
    public static function resolve($submitted, $stored)
    {
        return self::isMask($submitted) ? ($stored ?? '') : $submitted;
    }

    /**
     * @param array<string, mixed> $data
     * @param string[]             $path
     */
    private static function has(array $data, array $path): bool
    {
        foreach ($path as $key) {
            if (!is_array($data) || !array_key_exists($key, $data)) {
                return false;
            }

            $data = $data[$key];
        }

        return true;
    }

    /**
     * @param array<string, mixed> $data
     * @param string[]             $path
     *
     * @return mixed
     */
    private static function get(array $data, array $path)
    {
        foreach ($path as $key) {
            if (!is_array($data) || !array_key_exists($key, $data)) {
                return null;
            }

            $data = $data[$key];
        }

        return $data;
    }

    /**
     * @param array<string, mixed> $data
     * @param string[]             $path
     * @param mixed                $value
     */
    private static function set(array &$data, array $path, $value): void
    {
        $node = &$data;

        foreach ($path as $key) {
            $node = &$node[$key];
        }

        $node = $value;
    }
}
