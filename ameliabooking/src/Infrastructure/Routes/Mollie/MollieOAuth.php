<?php

/**
 * @copyright © Melograno Ventures. All rights reserved.
 * @licence   See COPYING.md for license details.
 */

namespace AmeliaBooking\Infrastructure\Routes\Mollie;

use AmeliaBooking\Application\Controller\Mollie\DisconnectFromMollieAccountDirectlyController;
use AmeliaBooking\Application\Controller\Mollie\FetchAccessTokenMollieController;
use AmeliaBooking\Application\Controller\Mollie\GetMollieAuthURLController;
use AmeliaVendor\Psr\Container\ContainerInterface;
use Slim\App;

/**
 * Class MollieOAuth
 *
 * @package AmeliaBooking\Infrastructure\Routes\Mollie
 */
class MollieOAuth
{
    /**
     * @param App<ContainerInterface|null> $app
     */
    public static function routes(App $app): void
    {
        $app->get('/mollie/authorization/url', GetMollieAuthURLController::class);

        $app->get('/mollie/authorization/token', FetchAccessTokenMollieController::class);

        $app->post('/mollie/authorization/token', FetchAccessTokenMollieController::class);

        $app->post('/mollie/disconnect/direct', DisconnectFromMollieAccountDirectlyController::class);
    }
}
