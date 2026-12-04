<?php

namespace AmeliaBooking\Application\Commands\Mollie;

use AmeliaBooking\Application\Commands\CommandHandler;
use AmeliaBooking\Application\Commands\CommandResult;
use AmeliaBooking\Application\Common\Exceptions\AccessDeniedException;
use AmeliaBooking\Infrastructure\Services\Middleware\MiddlewareConnectService;
use AmeliaBooking\Infrastructure\Services\Payment\MollieService;
use AmeliaBooking\Infrastructure\WP\WPMenu\PageSlugService;

/**
 * Class FetchAccessTokenMollieCommandHandler
 *
 * @package AmeliaBooking\Application\Commands\Mollie
 */
class FetchAccessTokenMollieCommandHandler extends CommandHandler
{
    /**
     * @param FetchAccessTokenMollieCommand $command
     *
     * @return CommandResult
     * @throws AccessDeniedException
     */
    public function handle(FetchAccessTokenMollieCommand $command): CommandResult
    {
        /** @var MiddlewareConnectService $connectService */
        $connectService = $this->container->get('infrastructure.middleware.connect.service');

        if ($command->getField('signature') === null) {
            $connectService->cancelHandoff('mollie', $command->getField('handoff'));

            return $this->getResult(false);
        }

        $handoff = $connectService->receiveToken(
            'mollie',
            $command->getField('access_token'),
            $command->getField('handoff'),
            $command->getField('signature')
        );

        /** @var MollieService $mollieService */
        $mollieService = $this->container->get('infrastructure.payment.mollie.service');

        $token = json_decode($handoff['accessToken'], true);

        return $this->getResult(
            $mollieService->connect(is_array($token) ? $token : null, ($handoff['options']['test_mode'] ?? null) === '1')
        );
    }

    private function getResult(bool $connected): CommandResult
    {
        $result = new CommandResult();

        if (!$connected) {
            $result->setResult(CommandResult::RESULT_ERROR);
            $result->setMessage('There has been an error retrieving the access token');
            $result->setUrl(PageSlugService::url('wpamelia-settings', '/payment?mollie=1', ['mollie_error' => '1']));

            return $result;
        }

        $result->setResult(CommandResult::RESULT_SUCCESS);
        $result->setMessage('Successfully fetched access token');
        $result->setUrl(PageSlugService::url('wpamelia-settings', '/payment?mollie=1'));

        return $result;
    }
}
