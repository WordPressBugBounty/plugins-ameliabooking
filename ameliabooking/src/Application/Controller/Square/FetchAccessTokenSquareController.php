<?php

namespace AmeliaBooking\Application\Controller\Square;

use AmeliaBooking\Application\Commands\Square\FetchAccessTokenSquareCommand;
use AmeliaBooking\Application\Controller\Controller;
use RuntimeException;
use AmeliaVendor\Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Class FetchAccessTokenSquareController
 *
 * @package AmeliaBooking\Application\Controller\Square
 */
class FetchAccessTokenSquareController extends Controller
{
    /**
     * Fields of the middleware's signed POST
     *
     * @var array
     */
    public $allowedFields = [
        'access_token',
        'handoff',
        'signature',
    ];

    /**
     * Instantiates the FetchAccessTokenSquareCommand to hand it over to the Command Handler
     *
     * @param Request $request
     * @param         $args
     *
     * @return FetchAccessTokenSquareCommand
     * @throws RuntimeException
     */
    protected function instantiateCommand(Request $request, $args): FetchAccessTokenSquareCommand
    {
        $command = new FetchAccessTokenSquareCommand($args);

        $this->setMiddlewareHandoffFields($command, $request);

        return $command;
    }
}
