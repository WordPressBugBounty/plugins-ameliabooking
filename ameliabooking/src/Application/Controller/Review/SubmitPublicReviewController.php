<?php

namespace AmeliaBooking\Application\Controller\Review;

use AmeliaBooking\Application\Commands\Review\SubmitPublicReviewCommand;
use AmeliaBooking\Application\Controller\Controller;
use AmeliaVendor\Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Class SubmitPublicReviewController
 *
 * @package AmeliaBooking\Application\Controller\Review
 */
class SubmitPublicReviewController extends Controller
{
    /**
     * @var array
     */
    protected $allowedFields = [
        'rating',
        'review',
        'ameliaNonce',
        'wpAmeliaNonce',
    ];

    /**
     * @param Request $request
     * @param         $args
     *
     * @return SubmitPublicReviewCommand
     */
    protected function instantiateCommand(Request $request, $args): SubmitPublicReviewCommand
    {
        $command = new SubmitPublicReviewCommand($args);

        $requestBody = (array)$request->getParsedBody();

        $this->setCommandFields($command, $requestBody);

        return $command;
    }
}
