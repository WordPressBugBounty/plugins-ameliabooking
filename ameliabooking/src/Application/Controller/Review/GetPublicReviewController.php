<?php

namespace AmeliaBooking\Application\Controller\Review;

use AmeliaBooking\Application\Commands\Review\GetPublicReviewCommand;
use AmeliaBooking\Application\Controller\Controller;
use AmeliaVendor\Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Class GetPublicReviewController
 *
 * @package AmeliaBooking\Application\Controller\Review
 */
class GetPublicReviewController extends Controller
{
    /**
     * @param Request $request
     * @param         $args
     *
     * @return GetPublicReviewCommand
     */
    protected function instantiateCommand(Request $request, $args): GetPublicReviewCommand
    {
        return new GetPublicReviewCommand($args);
    }
}
