<?php

namespace AmeliaBooking\Application\Controller\Review;

use AmeliaBooking\Application\Commands\Review\SendReviewRequestCommand;
use AmeliaBooking\Application\Controller\Controller;
use AmeliaVendor\Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Class SendReviewRequestController
 *
 * @package AmeliaBooking\Application\Controller\Review
 */
class SendReviewRequestController extends Controller
{
    /**
     * @param Request $request
     * @param         $args
     *
     * @return SendReviewRequestCommand
     */
    protected function instantiateCommand(Request $request, $args): SendReviewRequestCommand
    {
        $command = new SendReviewRequestCommand($args);

        return $command;
    }
}
