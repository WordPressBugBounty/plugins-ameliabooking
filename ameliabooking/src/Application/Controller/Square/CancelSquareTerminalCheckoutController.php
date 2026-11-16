<?php

namespace AmeliaBooking\Application\Controller\Square;

use AmeliaBooking\Application\Commands\Square\CancelSquareTerminalCheckoutCommand;
use AmeliaBooking\Application\Controller\Controller;
use AmeliaVendor\Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Class CancelSquareTerminalCheckoutController
 *
 * @package AmeliaBooking\Application\Controller\Square
 */
class CancelSquareTerminalCheckoutController extends Controller
{
    /**
     * @param Request $request
     * @param         $args
     *
     * @return CancelSquareTerminalCheckoutCommand
     */
    protected function instantiateCommand(Request $request, $args)
    {
        $command = new CancelSquareTerminalCheckoutCommand($args);
        $command->setToken($request);

        return $command;
    }
}
