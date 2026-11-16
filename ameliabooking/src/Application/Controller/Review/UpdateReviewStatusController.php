<?php

namespace AmeliaBooking\Application\Controller\Review;

use AmeliaBooking\Application\Commands\Review\UpdateReviewStatusCommand;
use AmeliaBooking\Application\Controller\Controller;
use AmeliaVendor\Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Class UpdateReviewStatusController
 *
 * @package AmeliaBooking\Application\Controller\Review
 */
class UpdateReviewStatusController extends Controller
{
    protected $allowedFields = [
        'status',
    ];

    /**
     * @param Request $request
     * @param         $args
     *
     * @return UpdateReviewStatusCommand
     */
    protected function instantiateCommand(Request $request, $args): UpdateReviewStatusCommand
    {
        $command = new UpdateReviewStatusCommand($args);

        $requestBody = (array)$request->getParsedBody();

        $this->setCommandFields($command, $requestBody);

        return $command;
    }
}
