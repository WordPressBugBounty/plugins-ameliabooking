<?php

namespace AmeliaBooking\Application\Controller\Mobile;

use AmeliaBooking\Application\Commands\Command;
use AmeliaBooking\Application\Controller\Controller;
use AmeliaVendor\Psr\Http\Message\ServerRequestInterface as Request;
use AmeliaVendor\Psr\Http\Message\ResponseInterface as Response;

/**
 * Base controller for authenticated /mobile/v1/ routes.
 *
 * Login (POST /mobile/v1/authenticate) does **not** use this class.
 *
 * Enforces two invariants so individual mobile controllers don't have to:
 *
 * 1. A Bearer token is required. If it is missing the response is a 409 JSON
 *    body with `data.reauthorize = true` — the same shape the mobile app
 *    already handles for expired sessions, so it drives the user back to
 *    the login screen rather than crashing.
 *
 * 2. The mobile context (`mobile-provider`) and the Bearer token are set on
 *    every command by `prepareCommand()`, so subclasses only build the command
 *    and the client never needs to send — or can fake — the source parameter.
 */
abstract class MobileV1Controller extends Controller
{
    /**
     * @param Request  $request
     * @param Response $response
     * @param          $args
     * @param bool     $validApiCall
     *
     * @return Response
     */
    public function __invoke(Request $request, Response $response, $args, $validApiCall = false): Response
    {
        $authHeader = $request->getHeaderLine('Authorization');
        $parts      = explode(' ', trim($authHeader));

        if (count($parts) !== 2 || $parts[0] !== 'Bearer' || empty($parts[1])) {
            $response = $response->withStatus(self::STATUS_CONFLICT);
            $response = $response->withHeader('Content-Type', 'application/json;charset=utf-8');
            $response->getBody()->write(
                json_encode(['message' => 'error', 'data' => ['reauthorize' => true]])
            );

            return $response;
        }

        return parent::__invoke($request, $response, $args, $validApiCall);
    }

    /**
     * Forces mobile-provider context and the Bearer token on the command
     * regardless of what the client sends, instead of reading the `source`
     * query param.
     */
    protected function prepareCommand(Command $command, Request $request): void
    {
        $command->setToken($request);
        $command->setPage('mobile-provider');
    }
}
