<?php

namespace AmeliaBooking\Application\Controller\Review;

use AmeliaBooking\Application\Commands\Review\GetReviewStatsCommand;
use AmeliaBooking\Application\Controller\Controller;
use AmeliaVendor\Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Class GetReviewStatsController
 *
 * @package AmeliaBooking\Application\Controller\Review
 */
class GetReviewStatsController extends Controller
{
    /**
     * @param Request $request
     * @param         $args
     *
     * @return GetReviewStatsCommand
     */
    protected function instantiateCommand(Request $request, $args): GetReviewStatsCommand
    {
        return new GetReviewStatsCommand($args);
    }
}
