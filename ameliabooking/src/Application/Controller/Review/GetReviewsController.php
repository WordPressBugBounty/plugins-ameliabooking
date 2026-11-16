<?php

namespace AmeliaBooking\Application\Controller\Review;

use AmeliaBooking\Application\Commands\Review\GetReviewsCommand;
use AmeliaBooking\Application\Controller\Controller;
use AmeliaVendor\Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Class GetReviewsController
 *
 * @package AmeliaBooking\Application\Controller\Review
 */
class GetReviewsController extends Controller
{
    /**
     * @param Request $request
     * @param         $args
     *
     * @return GetReviewsCommand
     */
    protected function instantiateCommand(Request $request, $args): GetReviewsCommand
    {
        $command = new GetReviewsCommand($args);

        $params = (array)$request->getQueryParams();

        $this->setArrayParams($params);

        $command->setField('params', $params);

        $this->setCommandFields($command, $params);

        return $command;
    }
}
