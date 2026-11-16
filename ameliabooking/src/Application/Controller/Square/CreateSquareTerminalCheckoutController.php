<?php

namespace AmeliaBooking\Application\Controller\Square;

use AmeliaBooking\Application\Commands\Square\CreateSquareTerminalCheckoutCommand;
use AmeliaBooking\Application\Controller\Controller;
use AmeliaVendor\Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Class CreateSquareTerminalCheckoutController
 *
 * @package AmeliaBooking\Application\Controller\Square
 */
class CreateSquareTerminalCheckoutController extends Controller
{
    /**
     * @var array
     */
    public $allowedFields = [
        'bookingId',
        'packageCustomerId',
        'deviceId',
    ];

    /**
     * @param Request $request
     * @param         $args
     *
     * @return CreateSquareTerminalCheckoutCommand
     */
    protected function instantiateCommand(Request $request, $args)
    {
        $command     = new CreateSquareTerminalCheckoutCommand($args);
        $requestBody = $request->getParsedBody();
        $this->setCommandFields($command, $requestBody);
        $command->setToken($request);

        return $command;
    }
}
