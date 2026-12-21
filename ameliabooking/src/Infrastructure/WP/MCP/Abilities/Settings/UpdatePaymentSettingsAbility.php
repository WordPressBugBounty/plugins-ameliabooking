<?php

/**
 * @copyright © Melograno Ventures. All rights reserved.
 * @licence   See LICENCE.md for license details.
 */

declare(strict_types=1);

namespace AmeliaBooking\Infrastructure\WP\MCP\Abilities\Settings;

use AmeliaBooking\Application\Controller\Settings\UpdateSettingsController;
use AmeliaBooking\Infrastructure\WP\MCP\Abilities\AbstractAmeliaAbility;
use AmeliaBooking\Infrastructure\WP\MCP\Support\McpApplicationInvoker;
use AmeliaBooking\Infrastructure\WP\MCP\Support\McpDataHelper;
use AmeliaBooking\Infrastructure\WP\MCP\Support\McpPermissions;
use AmeliaBooking\Infrastructure\WP\SettingsService\SettingsStorage;
use WP_Error;

class UpdatePaymentSettingsAbility extends AbstractAmeliaAbility
{
    /** @var array<int, string> */
    private const ALLOWED_SYMBOL_POSITIONS = array(
        'before',
        'beforeWithSpace',
        'after',
        'afterWithSpace',
    );

    public function getName(): string
    {
        return 'amelia/update-payment-settings';
    }

    protected function getLabel(): string
    {
        return __('Update Currency & Payment Display Settings', 'ameliabooking');
    }

    protected function getDescription(): string
    {
        return __(
            'Use when an administrator wants to update Amelia currency and price formatting settings'
            . ' (currency code, currency symbol, price symbol position, thousand/decimal price separator,'
            . ' number of decimals, hiding currency symbol on frontend, on-site payment toggle, or'
            . ' case-insensitive coupons). Omitted fields and all payment gateway credentials/keys are'
            . ' preserved untouched. Pass both currency and symbol together when switching currencies.',
            'ameliabooking'
        );
    }

    protected function getCategory(): string
    {
        return self::CATEGORY_WRITE;
    }

    protected function isIdempotent(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    protected function getInputSchema(): array
    {
        $properties = array(
            'currency'                   => array(
                'type'        => 'string',
                'minLength'   => 3,
                'maxLength'   => 3,
                'description' => 'Three-letter ISO 4217 currency code (e.g. "USD", "EUR", "GBP", "RSD").',
            ),
            'symbol'                     => array(
                'type'        => 'string',
                'minLength'   => 1,
                'maxLength'   => 10,
                'description' => 'Currency symbol displayed next to prices (e.g. "$", "€", "£", "RSD").',
            ),
            'priceSymbolPosition'        => array(
                'type'        => 'string',
                'enum'        => self::ALLOWED_SYMBOL_POSITIONS,
                'description' => 'Where to place the currency symbol: "before" ($100), '
                    . '"beforeWithSpace" ($ 100), "after" (100$), or "afterWithSpace" (100 $).',
            ),
            'priceSeparator'             => array(
                'type'        => 'integer',
                'minimum'     => 1,
                'maximum'     => 4,
                'description' => 'Number separator format: 1 = Comma-Dot (15,000.00), '
                    . '2 = Dot-Comma (15.000,00), 3 = Space-Dot (15 000.00), 4 = Space-Comma (15 000,00).',
            ),
            'priceNumberOfDecimals'      => array(
                'type'        => 'integer',
                'minimum'     => 0,
                'maximum'     => 4,
                'description' => 'Number of decimal digits displayed in prices (0 to 4).',
            ),
            'hideCurrencySymbolFrontend' => array(
                'type'        => 'boolean',
                'description' => 'Whether to hide the currency symbol on frontend booking forms.',
            ),
            'onSite'                     => array(
                'type'        => 'boolean',
                'description' => 'Whether On-site payment is enabled.',
            ),
        );

        if (McpPermissions::isCouponsAvailable()) {
            $properties['couponsCaseInsensitive'] = array(
                'type'        => 'boolean',
                'description' => 'Whether coupon codes are matched case-insensitively.',
            );
        }

        return array(
            'type'                 => 'object',
            'properties'           => $properties,
            'additionalProperties' => false,
        );
    }

    /**
     * @return array<string, mixed>
     */
    protected function getOutputSchema(): array
    {
        return array(
            'type'       => 'object',
            'properties' => array(
                'payments'      => array(
                    'type'       => 'object',
                    'properties' => array(
                        'currency'                   => array('type' => 'string'),
                        'symbol'                     => array('type' => 'string'),
                        'priceSymbolPosition'        => array('type' => 'string'),
                        'priceSeparator'             => array('type' => 'integer'),
                        'priceNumberOfDecimals'      => array('type' => 'integer'),
                        'hideCurrencySymbolFrontend' => array('type' => 'boolean'),
                        'onSite'                     => array('type' => 'boolean'),
                        'couponsCaseInsensitive'     => array('type' => 'boolean'),
                    ),
                ),
                'updatedFields' => array(
                    'type'  => 'array',
                    'items' => array('type' => 'string'),
                ),
            ),
        );
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>|WP_Error
     */
    public function execute(array $input)
    {
        // Read the persisted payments category, not the in-memory settings cache: the cache has
        // already been through Licence\DataModifier::modifySettings() (e.g. Basic forces
        // payments.stripe.connect.enabled = false) and some licences have no matching
        // restoreSettings(), so sending the cached category back would persist those licence
        // overrides and silently switch gateways off on a currency/symbol change.
        $currentPayments = self::getPersistedPayments();
        if ($currentPayments === null) {
            return new WP_Error(
                'amelia_settings_unavailable',
                __('Payment settings could not be read. Save payment settings in Amelia once and try again.', 'ameliabooking'),
                array('status' => 500)
            );
        }

        $merged = self::mergePaymentSettingsPayload($currentPayments, $input);
        if ($merged instanceof WP_Error) {
            return $merged;
        }

        $result = McpApplicationInvoker::invoke(
            UpdateSettingsController::class,
            array('payments' => $merged['payments'])
        );

        if ($result instanceof WP_Error) {
            return $result;
        }

        return array(
            'payments'      => self::projectPaymentDisplaySettings($merged['payments']),
            'updatedFields' => $merged['updatedFields'],
        );
    }

    /**
     * Raw `payments` category as stored in the amelia_settings option.
     *
     * @return array<string, mixed>|null
     */
    public static function getPersistedPayments(): ?array
    {
        $saved = SettingsStorage::getSavedSettings();

        if (!is_array($saved) || !isset($saved['payments']) || !is_array($saved['payments'])) {
            return null;
        }

        return $saved['payments'];
    }

    public function checkPermission(): bool
    {
        return McpPermissions::canWriteSettings();
    }

    /**
     * Pure merge helper preserving all existing gateway credentials and non-display settings.
     *
     * @param array<string, mixed> $existing
     * @param array<string, mixed> $input
     * @return array{payments: array<string, mixed>, updatedFields: array<int, string>}|WP_Error
     */
    public static function mergePaymentSettingsPayload(array $existing, array $input)
    {
        $payload       = $existing;
        $updatedFields = array();

        if (array_key_exists('currency', $input)) {
            $currency = strtoupper(sanitize_text_field(trim(McpDataHelper::toString($input['currency']))));
            if (preg_match('/^[A-Z]{3}$/', $currency) !== 1) {
                return new WP_Error(
                    'amelia_invalid_settings',
                    __('currency must be a 3-letter ISO 4217 code (e.g. "USD", "EUR", "RSD").', 'ameliabooking'),
                    array('status' => 400)
                );
            }
            $payload['currency'] = $currency;
            $updatedFields[]     = 'currency';
        }

        if (array_key_exists('symbol', $input)) {
            $symbol = sanitize_text_field(trim(McpDataHelper::toString($input['symbol'])));
            if ($symbol === '' || strlen($symbol) > 10) {
                return new WP_Error(
                    'amelia_invalid_settings',
                    __('symbol must be a non-empty string up to 10 characters.', 'ameliabooking'),
                    array('status' => 400)
                );
            }
            $payload['symbol'] = $symbol;
            $updatedFields[]   = 'symbol';
        }

        if (array_key_exists('priceSymbolPosition', $input)) {
            $position = sanitize_text_field(trim(McpDataHelper::toString($input['priceSymbolPosition'])));
            if (!in_array($position, self::ALLOWED_SYMBOL_POSITIONS, true)) {
                return new WP_Error(
                    'amelia_invalid_settings',
                    __('priceSymbolPosition must be one of: before, beforeWithSpace, after, afterWithSpace.', 'ameliabooking'),
                    array('status' => 400)
                );
            }
            $payload['priceSymbolPosition'] = $position;
            $updatedFields[]                = 'priceSymbolPosition';
        }

        if (array_key_exists('priceSeparator', $input)) {
            $sep = is_numeric($input['priceSeparator']) ? (int) $input['priceSeparator'] : 0;
            if ($sep < 1 || $sep > 4) {
                return new WP_Error(
                    'amelia_invalid_settings',
                    __('priceSeparator must be an integer between 1 and 4.', 'ameliabooking'),
                    array('status' => 400)
                );
            }
            $payload['priceSeparator'] = $sep;
            $updatedFields[]           = 'priceSeparator';
        }

        if (array_key_exists('priceNumberOfDecimals', $input)) {
            if (!is_numeric($input['priceNumberOfDecimals'])) {
                return new WP_Error(
                    'amelia_invalid_settings',
                    __('priceNumberOfDecimals must be an integer between 0 and 4.', 'ameliabooking'),
                    array('status' => 400)
                );
            }
            $decimals = (int) $input['priceNumberOfDecimals'];
            if ($decimals < 0 || $decimals > 4) {
                return new WP_Error(
                    'amelia_invalid_settings',
                    __('priceNumberOfDecimals must be an integer between 0 and 4.', 'ameliabooking'),
                    array('status' => 400)
                );
            }
            $payload['priceNumberOfDecimals'] = $decimals;
            $updatedFields[]                  = 'priceNumberOfDecimals';
        }

        if (array_key_exists('hideCurrencySymbolFrontend', $input)) {
            $payload['hideCurrencySymbolFrontend'] = McpDataHelper::toBool($input['hideCurrencySymbolFrontend']);
            $updatedFields[]                       = 'hideCurrencySymbolFrontend';
        }

        if (array_key_exists('onSite', $input)) {
            $payload['onSite'] = McpDataHelper::toBool($input['onSite']);
            $updatedFields[]   = 'onSite';
        }

        if (array_key_exists('couponsCaseInsensitive', $input)) {
            if (!McpPermissions::isCouponsAvailable()) {
                return new WP_Error(
                    'amelia_feature_unavailable',
                    __('Coupons are not available or enabled in your current Amelia setup.', 'ameliabooking'),
                    array('status' => 403)
                );
            }
            $payload['couponsCaseInsensitive'] = McpDataHelper::toBool($input['couponsCaseInsensitive']);
            $updatedFields[]                   = 'couponsCaseInsensitive';
        }

        if ($updatedFields === array()) {
            return new WP_Error(
                'amelia_empty_update',
                __('Provide at least one payment display setting field to update.', 'ameliabooking'),
                array('status' => 400)
            );
        }

        return array(
            'payments'      => $payload,
            'updatedFields' => $updatedFields,
        );
    }

    /**
     * @param array<string, mixed> $payments
     * @return array<string, mixed>
     */
    public static function projectPaymentDisplaySettings(array $payments): array
    {
        return array(
            'currency'                   => isset($payments['currency']) ? McpDataHelper::toString($payments['currency'], 'USD') : 'USD',
            'symbol'                     => isset($payments['symbol']) ? McpDataHelper::toString($payments['symbol'], '$') : '$',
            'priceSymbolPosition'        => isset($payments['priceSymbolPosition'])
                ? McpDataHelper::toString($payments['priceSymbolPosition'], 'before')
                : 'before',
            'priceSeparator'             => isset($payments['priceSeparator']) ? McpDataHelper::toInt($payments['priceSeparator'], 1) : 1,
            'priceNumberOfDecimals'      => isset($payments['priceNumberOfDecimals']) ? McpDataHelper::toInt($payments['priceNumberOfDecimals'], 2) : 2,
            'hideCurrencySymbolFrontend' => isset($payments['hideCurrencySymbolFrontend'])
                ? McpDataHelper::toBool($payments['hideCurrencySymbolFrontend'])
                : false,
            'onSite'                     => isset($payments['onSite'])
                ? McpDataHelper::toBool($payments['onSite'], true)
                : true,
            'couponsCaseInsensitive'     => isset($payments['couponsCaseInsensitive'])
                ? McpDataHelper::toBool($payments['couponsCaseInsensitive'])
                : false,
        );
    }
}
