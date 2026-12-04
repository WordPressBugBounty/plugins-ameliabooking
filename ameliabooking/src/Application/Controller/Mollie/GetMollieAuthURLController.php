<?php

namespace AmeliaBooking\Application\Controller\Mollie;

use AmeliaBooking\Application\Commands\Mollie\GetMollieAuthURLCommand;
use AmeliaBooking\Application\Controller\Controller;
use AmeliaVendor\Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Class GetMollieAuthURLController
 *
 * @package AmeliaBooking\Application\Controller\Mollie
 */
class GetMollieAuthURLController extends Controller
{
    /**
     * @param Request              $request
     * @param array<string, mixed> $args
     *
     * @return GetMollieAuthURLCommand
     */
    protected function instantiateCommand(Request $request, $args): GetMollieAuthURLCommand
    {
        $command     = new GetMollieAuthURLCommand($args);
        $queryParams = (array)$request->getQueryParams();

        if (array_key_exists('testMode', $queryParams)) {
            $command->setField('testMode', $queryParams['testMode']);
        }

        $this->setCommandFields($command, $request->getParsedBody());

        return $command;
    }
}
