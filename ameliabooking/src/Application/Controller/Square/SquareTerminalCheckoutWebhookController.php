<?php

namespace AmeliaBooking\Application\Controller\Square;

use AmeliaBooking\Application\Commands\Square\SquareTerminalCheckoutWebhookCommand;
use AmeliaBooking\Application\Controller\Controller;
use AmeliaVendor\Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Class SquareTerminalCheckoutWebhookController
 *
 * @package AmeliaBooking\Application\Controller\Square
 */
class SquareTerminalCheckoutWebhookController extends Controller
{
    /**
     * @var array
     */
    protected $allowedFields = [
        'data',
        'signature',
        'event_id',
    ];

    /**
     * @param Request $request
     * @param         $args
     *
     * @return SquareTerminalCheckoutWebhookCommand
     */
    protected function instantiateCommand(Request $request, $args)
    {
        $command     = new SquareTerminalCheckoutWebhookCommand($args);
        $requestBody = $request->getParsedBody();
        $this->setCommandFields($command, $requestBody);

        return $command;
    }
}
