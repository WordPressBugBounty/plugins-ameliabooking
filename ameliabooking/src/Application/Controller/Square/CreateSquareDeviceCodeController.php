<?php

namespace AmeliaBooking\Application\Controller\Square;

use AmeliaBooking\Application\Commands\Square\CreateSquareDeviceCodeCommand;
use AmeliaBooking\Application\Controller\Controller;
use AmeliaVendor\Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Class CreateSquareDeviceCodeController
 *
 * @package AmeliaBooking\Application\Controller\Square
 */
class CreateSquareDeviceCodeController extends Controller
{
    /**
     * Fields that can be received from front-end
     *
     * @var array
     */
    public $allowedFields = [
        'name',
    ];

    /**
     * @param Request $request
     * @param         $args
     *
     * @return CreateSquareDeviceCodeCommand
     */
    protected function instantiateCommand(Request $request, $args)
    {
        $command     = new CreateSquareDeviceCodeCommand($args);
        $requestBody = $request->getParsedBody();
        $this->setCommandFields($command, $requestBody);
        $command->setToken($request);

        return $command;
    }
}
