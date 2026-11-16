<?php

namespace AmeliaBooking\Application\Controller\Review;

use AmeliaBooking\Application\Commands\Review\GetReviewAggregatesCommand;
use AmeliaBooking\Application\Controller\Controller;
use AmeliaVendor\Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Class GetReviewAggregatesController
 *
 * @package AmeliaBooking\Application\Controller\Review
 */
class GetReviewAggregatesController extends Controller
{
    /**
     * @param Request $request
     * @param         $args
     *
     * @return GetReviewAggregatesCommand
     */
    protected function instantiateCommand(Request $request, $args): GetReviewAggregatesCommand
    {
        $command = new GetReviewAggregatesCommand($args);

        $params = (array)$request->getQueryParams();

        $this->setArrayParams($params);

        $command->setField('params', $params);

        return $command;
    }
}
