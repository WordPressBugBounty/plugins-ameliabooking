<?php

/**
 * @copyright © Melograno Ventures. All rights reserved.
 * @licence   See COPYING.md for license details.
 */

namespace AmeliaBooking\Infrastructure\Routes\Square;

use AmeliaBooking\Application\Controller\Square\DisconnectFromSquareAccountController;
use AmeliaBooking\Application\Controller\Square\DisconnectFromSquareAccountDirectlyController;
use AmeliaBooking\Application\Controller\Square\FetchAccessTokenSquareController;
use AmeliaBooking\Application\Controller\Square\GetSquareAuthURLController;
use AmeliaBooking\Application\Controller\Square\SquareRefundWebhookController;
use Slim\App;

/**
 * Class Square
 *
 * @package AmeliaBooking\Infrastructure\Routes\Square
 */
class Square
{
    /**
     * @param App $app
     */
    public static function routes(App $app): void
    {
        $app->get('/square/authorization/url', GetSquareAuthURLController::class);

        // POST: the signed token handoff. GET: the middleware reporting a denied or failed connect.
        $app->get('/square/authorization/token', FetchAccessTokenSquareController::class);

        $app->post('/square/authorization/token', FetchAccessTokenSquareController::class);

        $app->post('/square/disconnect', DisconnectFromSquareAccountController::class);

        $app->post('/square/disconnect/direct', DisconnectFromSquareAccountDirectlyController::class);

        $app->post('/square/refund', SquareRefundWebhookController::class);
    }
}
