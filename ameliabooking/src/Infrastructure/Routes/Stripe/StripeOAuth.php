<?php

/**
 * @copyright © Melograno Ventures. All rights reserved.
 * @licence   See COPYING.md for license details.
 */

namespace AmeliaBooking\Infrastructure\Routes\Stripe;

use AmeliaBooking\Application\Controller\Stripe\DisconnectFromStripeAccountDirectlyController;
use AmeliaBooking\Application\Controller\Stripe\FetchAccessTokenStripeController;
use AmeliaBooking\Application\Controller\Stripe\GetStripeAuthURLController;
use AmeliaVendor\Psr\Container\ContainerInterface;
use Slim\App;

/**
 * Class StripeOAuth
 *
 * @package AmeliaBooking\Infrastructure\Routes\Stripe
 */
class StripeOAuth
{
    /**
     * @param App<ContainerInterface|null> $app
     */
    public static function routes(App $app): void
    {
        $app->get('/stripe/authorization/url', GetStripeAuthURLController::class);

        $app->get('/stripe/authorization/token', FetchAccessTokenStripeController::class);

        $app->post('/stripe/authorization/token', FetchAccessTokenStripeController::class);

        $app->post('/stripe/disconnect/direct', DisconnectFromStripeAccountDirectlyController::class);
    }
}
