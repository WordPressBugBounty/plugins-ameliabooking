<?php

namespace AmeliaBooking\Infrastructure\Routes\Tag;

use AmeliaBooking\Application\Controller\Tag\GetTagsController;
use AmeliaBooking\Application\Controller\Tag\SaveTagsController;
use AmeliaVendor\Psr\Container\ContainerInterface;
use Slim\App;

/**
 * Class Tag
 *
 * @package AmeliaBooking\Infrastructure\Routes\Tag
 */
class Tag
{
    /**
     * @param App<ContainerInterface|null> $app
     */
    public static function routes(App $app): void
    {
        $app->get('/tags', GetTagsController::class);

        $app->post('/tags/save', SaveTagsController::class);
    }
}
