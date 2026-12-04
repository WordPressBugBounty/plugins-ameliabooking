<?php

namespace AmeliaBooking\Application\Controller\Mollie;

use AmeliaBooking\Application\Commands\Mollie\DisconnectFromMollieAccountDirectlyCommand;
use AmeliaBooking\Application\Controller\Controller;
use AmeliaVendor\Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Class DisconnectFromMollieAccountDirectlyController
 *
 * @package AmeliaBooking\Application\Controller\Mollie
 */
class DisconnectFromMollieAccountDirectlyController extends Controller
{
    /**
     * @var string[]
     */
    public $allowedFields = [
        'data'
    ];

    /**
     * @param Request              $request
     * @param array<string, mixed> $args
     *
     * @return DisconnectFromMollieAccountDirectlyCommand
     */
    protected function instantiateCommand(Request $request, $args): DisconnectFromMollieAccountDirectlyCommand
    {
        $command     = new DisconnectFromMollieAccountDirectlyCommand($args);
        $requestBody = $request->getParsedBody();
        $this->setCommandFields($command, $requestBody);
        $command->setToken($request);

        return $command;
    }
}
