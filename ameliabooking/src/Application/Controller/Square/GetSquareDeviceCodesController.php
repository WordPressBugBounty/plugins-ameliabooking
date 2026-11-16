<?php

namespace AmeliaBooking\Application\Controller\Square;

use AmeliaBooking\Application\Commands\Square\GetSquareDeviceCodesCommand;
use AmeliaBooking\Application\Controller\Controller;
use AmeliaVendor\Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Class GetSquareDeviceCodesController
 *
 * @package AmeliaBooking\Application\Controller\Square
 */
class GetSquareDeviceCodesController extends Controller
{
    /**
     * @param Request $request
     * @param         $args
     *
     * @return GetSquareDeviceCodesCommand
     */
    protected function instantiateCommand(Request $request, $args)
    {
        $command = new GetSquareDeviceCodesCommand($args);
        $command->setToken($request);

        return $command;
    }
}
