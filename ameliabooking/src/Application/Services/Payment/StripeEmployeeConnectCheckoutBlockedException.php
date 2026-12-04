<?php

/**
 * @copyright © Melograno Ventures. All rights reserved.
 * @licence   See LICENCE.md for license details.
 */

namespace AmeliaBooking\Application\Services\Payment;

use Exception;

/**
 * Checkout attempted an employee Stripe Connect split while the merchant uses OAuth credentials.
 */
final class StripeEmployeeConnectCheckoutBlockedException extends Exception
{
}
