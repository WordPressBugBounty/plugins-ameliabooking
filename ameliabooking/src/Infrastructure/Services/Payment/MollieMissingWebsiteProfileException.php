<?php

namespace AmeliaBooking\Infrastructure\Services\Payment;

/**
 * Thrown when Mollie OAuth is connected but no usable website profile is available at payment time.
 */
class MollieMissingWebsiteProfileException extends \RuntimeException
{
    public const MESSAGE = 'Mollie payments require a website profile. Verify your profile in the Mollie dashboard, then try again.';

    public function __construct()
    {
        parent::__construct(self::MESSAGE);
    }
}
