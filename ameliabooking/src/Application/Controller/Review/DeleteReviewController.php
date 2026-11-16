<?php

namespace AmeliaBooking\Application\Controller\Review;

use AmeliaBooking\Application\Commands\Review\DeleteReviewCommand;
use AmeliaBooking\Application\Controller\Controller;
use AmeliaVendor\Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Class DeleteReviewController
 *
 * @package AmeliaBooking\Application\Controller\Review
 */
class DeleteReviewController extends Controller
{
    /**
     * @param Request $request
     * @param         $args
     *
     * @return DeleteReviewCommand
     */
    protected function instantiateCommand(Request $request, $args): DeleteReviewCommand
    {
        return new DeleteReviewCommand($args);
    }
}
