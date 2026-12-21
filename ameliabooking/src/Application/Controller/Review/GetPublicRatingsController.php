<?php

namespace AmeliaBooking\Application\Controller\Review;

use AmeliaBooking\Application\Commands\Review\GetPublicRatingsCommand;
use AmeliaBooking\Application\Controller\Controller;
use AmeliaVendor\Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Class GetPublicRatingsController
 *
 * @package AmeliaBooking\Application\Controller\Review
 */
class GetPublicRatingsController extends Controller
{
    /**
     * @param Request $request
     * @param mixed   $args
     *
     * @return GetPublicRatingsCommand
     */
    protected function instantiateCommand(Request $request, $args): GetPublicRatingsCommand
    {
        return new GetPublicRatingsCommand($args);
    }
}
