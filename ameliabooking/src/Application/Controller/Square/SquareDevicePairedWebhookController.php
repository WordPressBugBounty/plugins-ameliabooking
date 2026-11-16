<?php

namespace AmeliaBooking\Application\Controller\Square;

use AmeliaBooking\Application\Commands\Square\SquareDevicePairedWebhookCommand;
use AmeliaBooking\Application\Controller\Controller;
use AmeliaVendor\Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Class SquareDevicePairedWebhookController
 *
 * @package AmeliaBooking\Application\Controller\Square
 */
class SquareDevicePairedWebhookController extends Controller
{
    /**
     * Fields for Square device paired webhook that can be received from middleware
     *
     * @var array
     */
    protected $allowedFields = [
        'data',
        'signature',
    ];

    /**
     * @param Request $request
     * @param         $args
     *
     * @return SquareDevicePairedWebhookCommand
     */
    protected function instantiateCommand(Request $request, $args)
    {
        $command     = new SquareDevicePairedWebhookCommand($args);
        $requestBody = $request->getParsedBody();
        $this->setCommandFields($command, $requestBody);

        return $command;
    }
}
