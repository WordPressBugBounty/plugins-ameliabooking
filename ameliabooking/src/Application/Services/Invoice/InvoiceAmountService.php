<?php

namespace AmeliaBooking\Application\Services\Invoice;

/**
 * Rounds the invoice amounts to cents so that they add up.
 *
 * Booking amounts are kept unrounded (99.99 with 20% tax included is 83.325 + 16.665), while an
 * invoice prints cents. Rounding each part on its own makes the parts disagree with the total
 * (83.33 + 16.67 = 100.00). Here the net amounts, discounts and fixed taxes are rounded first, and
 * the tax takes the cent that is left over, so that the invoice total stays the amount charged.
 * EN16931 allows the tax of a group to differ from its taxable amount x rate by 0.01 (BR-CO-17).
 *
 * @package AmeliaBooking\Application\Services\Invoice
 */
class InvoiceAmountService
{
    /** Amounts below half a cent are treated as zero */
    private const HALF_CENT = 0.005;

    /**
     * Document amounts as the PDF prints them: Subtotal - Discount + Tax = Invoice total.
     *
     * @param float $subtotal net amount before discounts, unrounded
     * @param float $discount coupon discount and deduction, unrounded
     * @param float $tax      tax of the discounted amount, unrounded
     *
     * @return array
     */
    public function getSummary(float $subtotal, float $discount, float $tax): array
    {
        $roundedSubtotal = self::cents($subtotal);

        $roundedDiscount = $this->getDiscount($subtotal, $discount, $roundedSubtotal);

        // The amount charged: a fully discounted booking carries no tax, and no total is below zero
        $total = $subtotal - $discount;
        $total = round(max($total + ($total >= self::HALF_CENT ? $tax : 0), 0), 2) + 0.0;

        // Untaxed, there is no tax to take the cent the rounding leaves: the discount takes it, or with no
        // discount the subtotal is the total (10 less 0.375 is 9.625, charged 9.63: 10.00 - 0.37)
        if ($tax < self::HALF_CENT) {
            if ($discount > 0) {
                $roundedDiscount = max(self::cents($roundedSubtotal - $total), 0.0);
            }

            return [
                'subtotal' => $discount > 0 ? self::cents($total + $roundedDiscount) : $total,
                'discount' => $roundedDiscount,
                'tax'      => 0.0,
                'total'    => $total,
            ];
        }

        $taxable = self::cents($roundedSubtotal - $roundedDiscount);

        return [
            'subtotal' => $roundedSubtotal,
            'discount' => $roundedDiscount,
            'tax'      => $total > 0 ? self::cents($total - $taxable) : 0.0,
            'total'    => $total,
        ];
    }

    /**
     * Invoice lines, tax groups and document totals for the XML invoice (EN16931 BR-CO-10 to BR-CO-17).
     *
     * @param array $items       invoice items (getInvoicePlaceholdersData)
     * @param bool  $includedTax tax included in prices, for items that don't say
     * @param float $total       invoice total, the amount charged
     *
     * @return array
     */
    public function getXmlAmounts(array $items, bool $includedTax, float $total): array
    {
        // Event tickets after the first one carry the tax rate but not its type
        $defaultType = '';

        foreach ($items as $item) {
            if (!empty($item['invoice_tax']) && !empty($item['invoice_tax_type'])) {
                $defaultType = $item['invoice_tax_type'];

                break;
            }
        }

        $lines  = [];
        $groups = [];

        foreach ($items as $item) {
            $type = !empty($item['invoice_tax_type']) ? $item['invoice_tax_type'] : $defaultType;

            $tax = !empty($item['invoice_tax']) ? (float)$item['invoice_tax'] : 0.0;

            $included = array_key_exists('invoice_tax_excluded', $item) && $item['invoice_tax_excluded'] !== null
                ? !$item['invoice_tax_excluded']
                : $includedTax;

            $key = $type === 'fixed' ? '0' : (string)($item['invoice_tax_rate'] ?? '0');

            $rate = floatval(str_replace('%', '', $key));

            $gross = (float)$item['invoice_unit_price'] * $item['invoice_qty'];

            // The net price as the booking computes it (TaxApplicationService::getBasePrice), not gross - tax:
            // 99.99 / 1.2 is 83.325, while 99.99 - 16.665 is a hair below it and rounds to 83.32. Also when
            // the tax amount is 0: a fully discounted item still has its tax included in the gross price.
            if ($included && $type !== 'fixed' && $rate) {
                $net = $gross / (1 + $rate / 100);
            } else {
                $net = $gross - ($included ? $tax : 0);
            }

            $discount = !empty($item['service_discount'])
                ? (float)$item['service_discount']
                : (!empty($item['invoice_discount']) ? (float)$item['invoice_discount'] : 0.0);

            // A fully discounted item carries no fixed tax
            $charge = $type === 'fixed' && $net - $discount >= self::HALF_CENT ? self::cents($tax) : 0.0;

            $lines[] = [
                'net'    => self::cents($net),
                'charge' => $charge,
                'price'  => self::getUnitPrice(self::cents($net), (float)$item['invoice_qty']),
            ];

            if (empty($groups[$key])) {
                $groups[$key] = [
                    'invoice_tax_rate' => $key,
                    'invoice_tax_type' => $type,
                    'net'              => 0.0,
                    'roundedNet'       => 0.0,
                    'rawDiscount'      => 0.0,
                    'charge'           => 0.0,
                ];
            }

            $groups[$key]['net']         += $net;
            $groups[$key]['roundedNet']  += self::cents($net);
            $groups[$key]['rawDiscount'] += $discount;
            $groups[$key]['charge']      += $charge;
        }

        $lineExtension = 0.0;
        $allowance     = 0.0;
        $charge        = 0.0;
        $tax           = 0.0;

        foreach ($groups as $key => $group) {
            $amount = self::cents($group['roundedNet']);

            $discount = $this->getDiscount($group['net'], $group['rawDiscount'], $amount);

            $taxable = self::cents($amount - $discount);

            $rate = floatval(str_replace('%', '', $key));

            $groups[$key]['amount']        = $amount;
            $groups[$key]['discount']      = $discount;
            $groups[$key]['taxable']       = $taxable;
            $groups[$key]['charge']        = self::cents($group['charge']);
            $groups[$key]['taxableAmount'] = self::cents($taxable + $group['charge']);
            $groups[$key]['invoice_tax']   = $group['invoice_tax_type'] !== 'fixed' && $rate
                ? self::cents($taxable * $rate / 100)
                : 0.0;

            $lineExtension += $amount;
            $allowance     += $discount;
            $charge        += $groups[$key]['charge'];
            $tax           += $groups[$key]['invoice_tax'];
        }

        $taxExclusive = self::cents($lineExtension - $allowance + $charge);

        // The cent the rounding leaves goes to the tax of the largest taxed group
        $residual = self::cents($total - $taxExclusive - $tax);

        if ($residual && abs($residual) < 0.015) {
            $largest = null;

            foreach ($groups as $key => $group) {
                if (
                    $group['invoice_tax'] > 0 &&
                    $group['invoice_tax'] + $residual >= 0 &&
                    ($largest === null || $group['taxable'] > $groups[$largest]['taxable'])
                ) {
                    $largest = $key;
                }
            }

            if ($largest !== null) {
                $groups[$largest]['invoice_tax'] = self::cents($groups[$largest]['invoice_tax'] + $residual);

                $tax += $residual;
            }
        }

        $tax = self::cents($tax);

        return [
            'lines'         => $lines,
            'groups'        => $groups,
            'lineExtension' => self::cents($lineExtension),
            'allowance'     => self::cents($allowance),
            'charge'        => self::cents($charge),
            'taxExclusive'  => $taxExclusive,
            'tax'           => $tax,
            'taxInclusive'  => self::cents($taxExclusive + $tax),
            // Whatever the tax could not take, so that the payable amount stays the amount charged
            'rounding'      => self::cents($total - $taxExclusive - $tax),
        ];
    }

    /**
     * Rounds to cents as the booking form shows amounts (JavaScript toFixed): from the exact binary
     * value, so 16.665, stored as 16.66499..., is 16.66, and an exact half cent goes up, so 0.125 is
     * 0.13 (sprintf('%.2f') rounds that one to even, 0.12). Unlike round(), this doesn't change between
     * PHP versions. Never returns -0.0, which number_format() would print as "-0.00".
     *
     * @param float $value
     *
     * @return float
     */
    private static function cents(float $value): float
    {
        // The exact decimal digits of the binary value: 53 is the most sprintf prints, and more than a
        // double needs to tell an amount from a half cent. %F, unlike %f, ignores the locale's decimal comma.
        [$whole, $fraction] = explode('.', sprintf('%.53F', abs($value)));

        $cents = (int)$whole * 100 + (int)substr($fraction, 0, 2) + ((int)$fraction[2] >= 5 ? 1 : 0);

        return ($value < 0 ? -$cents : $cents) / 100 + 0.0;
    }

    /**
     * Net unit price of an invoice line (UBL PriceAmount), as a decimal string. Quantity x price must stay
     * within 0.02 of the line amount (PEPPOL-EN16931-R120), so the price keeps as many decimals as the
     * quantity needs: rounded to d decimals it is off by at most half a unit of the last one, times the
     * quantity, and 10^d >= 50 x quantity keeps that within 0.01. 833.33 for 10 is 83.333, not 83.33;
     * trailing zeros past the cents are dropped, so 90.00 for 3 is 30.00.
     *
     * @param float $net      line amount, rounded to cents
     * @param float $quantity
     *
     * @return string
     */
    private static function getUnitPrice(float $net, float $quantity): string
    {
        if ($quantity <= 0) {
            return number_format($net, 2, '.', '');
        }

        $price = number_format($net / $quantity, max(2, (int)ceil(log10(50 * $quantity))), '.', '');

        return (string)preg_replace('/(\.\d{2}\d*?)0+$/', '$1', $price);
    }

    /**
     * Rounded discount, no larger than the rounded amount it comes off.
     *
     * @param float $amount        amount before the discount, unrounded
     * @param float $discount      discount, unrounded
     * @param float $roundedAmount amount before the discount, rounded
     *
     * @return float
     */
    private function getDiscount(float $amount, float $discount, float $roundedAmount): float
    {
        if ($discount <= 0) {
            return 0.0;
        }

        // Unrounded, the discount takes the whole amount: so must the rounded one
        if ($amount - $discount < self::HALF_CENT) {
            return $roundedAmount;
        }

        return min(self::cents($discount), $roundedAmount);
    }
}
