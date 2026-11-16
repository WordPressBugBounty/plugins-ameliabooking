<?php

/**
 * @copyright © Melograno Ventures. All rights reserved.
 * @licence   See COPYING.md for license details.
 */

namespace AmeliaBooking\Infrastructure\Routes\Square;

use AmeliaBooking\Application\Controller\Square\CancelSquareTerminalCheckoutController;
use AmeliaBooking\Application\Controller\Square\CreateSquareDeviceCodeController;
use AmeliaBooking\Application\Controller\Square\CreateSquareTerminalCheckoutController;
use AmeliaBooking\Application\Controller\Square\GetSquareDeviceCodesController;
use AmeliaBooking\Application\Controller\Square\GetSquareTerminalCheckoutController;
use AmeliaBooking\Application\Controller\Square\SquareDevicePairedWebhookController;
use AmeliaBooking\Application\Controller\Square\SquareTerminalCheckoutWebhookController;
use Slim\App;

/**
 * Square POS (terminal pairing and charging), available from the Starter licence.
 *
 * @package AmeliaBooking\Infrastructure\Routes\Square
 */
class SquarePos
{
    /**
     * @param App $app
     *
     * @return void
     */
    public static function routes(App $app): void
    {
        $app->get('/square/device-codes', GetSquareDeviceCodesController::class);

        $app->post('/square/device-codes', CreateSquareDeviceCodeController::class);

        $app->post('/square/device/paired', SquareDevicePairedWebhookController::class);

        $app->post('/square/terminal/checkout', CreateSquareTerminalCheckoutController::class);

        $app->get('/square/terminal/checkout/{checkoutId}', GetSquareTerminalCheckoutController::class);

        $app->post('/square/terminal/checkout/{checkoutId}/cancel', CancelSquareTerminalCheckoutController::class);

        $app->post('/square/terminal/checkout/webhook', SquareTerminalCheckoutWebhookController::class);
    }
}
