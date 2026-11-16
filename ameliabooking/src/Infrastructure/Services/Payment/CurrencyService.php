<?php

/**
 * @copyright © Melograno Ventures. All rights reserved.
 * @licence   See LICENCE.md for license details.
 */

namespace AmeliaBooking\Infrastructure\Services\Payment;

use AmeliaBooking\Domain\Services\Settings\SettingsService;
use AmeliaBooking\Domain\ValueObjects\Number\Float\Price;
use Money\Currencies\ISOCurrencies;
use Money\Currency;
use Money\Exception\ParserException;
use Money\Exception\UnknownCurrencyException;
use Money\Formatter\DecimalMoneyFormatter;
use Money\Money;
use Money\Parser\DecimalMoneyParser;

/**
 * Class CurrencyService
 */
class CurrencyService
{
    /**
     * @var SettingsService $settingsService
     */
    protected $settingsService;

    /**
     * CurrencyService constructor.
     *
     * @param SettingsService $settingsService
     */
    public function __construct(
        SettingsService $settingsService
    ) {
        $this->settingsService = $settingsService;
    }

    /**
     * @param Price  $amount
     *
     * @return string
     * @throws ParserException
     */
    public function getAmountInFractionalUnit($amount)
    {
        $currencies = new ISOCurrencies();

        $moneyParser = new DecimalMoneyParser($currencies);

        return $moneyParser->parse(
            (string)$amount->getValue(),
            $this->settingsService->getCategorySettings('payments')['currency']
        )->getAmount();
    }

    /**
     * Converts an amount expressed in the smallest unit of the currency back to its decimal value.
     * The factor is currency specific: 1 for JPY and KRW, 100 for USD and EUR, 1000 for BHD, KWD and TND.
     *
     * @param int|string  $amount
     * @param string|null $currency ISO code, falls back to the currency from payment settings
     *
     * @return float
     * @throws UnknownCurrencyException
     */
    public function getAmountFromFractionalUnit($amount, $currency = null)
    {
        $currencies = new ISOCurrencies();

        $settingsCurrency = $this->settingsService->getCategorySettings('payments')['currency'];

        $currencyObject = new Currency(strtoupper((string)($currency ?: $settingsCurrency)));

        if (!$currencies->contains($currencyObject)) {
            $currencyObject = new Currency(strtoupper((string)$settingsCurrency));
        }

        $moneyFormatter = new DecimalMoneyFormatter($currencies);

        return (float)$moneyFormatter->format(new Money((int)$amount, $currencyObject));
    }
}
