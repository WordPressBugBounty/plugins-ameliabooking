<?php

namespace AmeliaBooking\Application\Controller\Square;

use AmeliaBooking\Application\Commands\Square\DisconnectFromSquareAccountCommand;
use AmeliaBooking\Application\Controller\Controller;
use AmeliaVendor\Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Class DisconnectFromSquareAccountController
 *
 * @package AmeliaBooking\Application\Controller\Square
 */
class DisconnectFromSquareAccountController extends Controller
{
    /**
     * Fields that can be received from front-end
     *
     * @var array
     */
    public $allowedFields = [
        'data',
        'merchant_id',
        'event_id',
        'timestamp',
        'webhook_signature',
    ];


    /**
     * @param Request $request
     * @param         $args
     *
     * @return DisconnectFromSquareAccountCommand
     */
    protected function instantiateCommand(Request $request, $args)
    {
        $command     = new DisconnectFromSquareAccountCommand($args);
        $requestBody = $request->getParsedBody();
        $this->setCommandFields($command, $requestBody);
        $command->setToken($request);

        return $command;
    }
}
