<?php

namespace AmeliaBooking\Application\Controller\Mollie;

use AmeliaBooking\Application\Commands\Mollie\FetchAccessTokenMollieCommand;
use AmeliaBooking\Application\Controller\Controller;
use AmeliaVendor\Psr\Http\Message\ServerRequestInterface as Request;
use RuntimeException;

/**
 * Class FetchAccessTokenMollieController
 *
 * @package AmeliaBooking\Application\Controller\Mollie
 */
class FetchAccessTokenMollieController extends Controller
{
    /**
     * @var string[]
     */
    public $allowedFields = [
        'access_token',
        'handoff',
        'signature',
    ];

    /**
     * @param Request              $request
     * @param array<string, mixed> $args
     *
     * @return FetchAccessTokenMollieCommand
     * @throws RuntimeException
     */
    protected function instantiateCommand(Request $request, $args): FetchAccessTokenMollieCommand
    {
        $command = new FetchAccessTokenMollieCommand($args);

        $this->setMiddlewareHandoffFields($command, $request);

        return $command;
    }
}
