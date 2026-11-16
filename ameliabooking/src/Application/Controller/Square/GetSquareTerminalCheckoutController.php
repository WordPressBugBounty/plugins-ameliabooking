<?php

namespace AmeliaBooking\Application\Controller\Square;

use AmeliaBooking\Application\Commands\Square\GetSquareTerminalCheckoutCommand;
use AmeliaBooking\Application\Controller\Controller;
use AmeliaVendor\Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Class GetSquareTerminalCheckoutController
 *
 * @package AmeliaBooking\Application\Controller\Square
 */
class GetSquareTerminalCheckoutController extends Controller
{
    /**
     * @param Request $request
     * @param         $args
     *
     * @return GetSquareTerminalCheckoutCommand
     */
    protected function instantiateCommand(Request $request, $args)
    {
        $command = new GetSquareTerminalCheckoutCommand($args);
        $command->setToken($request);

        return $command;
    }
}
