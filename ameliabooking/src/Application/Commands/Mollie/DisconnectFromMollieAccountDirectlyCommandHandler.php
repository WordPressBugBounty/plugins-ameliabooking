<?php

namespace AmeliaBooking\Application\Commands\Mollie;

use AmeliaBooking\Application\Commands\CommandHandler;
use AmeliaBooking\Application\Commands\CommandResult;
use AmeliaBooking\Application\Common\Exceptions\AccessDeniedException;
use AmeliaBooking\Domain\Entity\Entities;
use AmeliaBooking\Infrastructure\Services\Payment\PaymentConnectMiddlewareService;
use AmeliaBooking\Infrastructure\Services\Payment\MollieService;

/**
 * Class DisconnectFromMollieAccountDirectlyCommandHandler
 *
 * @package AmeliaBooking\Application\Commands\Mollie
 */
class DisconnectFromMollieAccountDirectlyCommandHandler extends CommandHandler
{
    /**
     * @param DisconnectFromMollieAccountDirectlyCommand $command
     *
     * @return CommandResult
     * @throws AccessDeniedException
     */
    public function handle(DisconnectFromMollieAccountDirectlyCommand $command): CommandResult
    {
        if (!$this->getContainer()->getPermissionsService()->currentUserCanWrite(Entities::SETTINGS)) {
            throw new AccessDeniedException('You are not allowed to write settings.');
        }

        /** @var MollieService $mollieService */
        $mollieService = $this->container->get('infrastructure.payment.mollie.service');

        $result = new CommandResult();

        $disconnected = $mollieService->disconnectAccount();

        if ($disconnected === PaymentConnectMiddlewareService::FAILED) {
            $result->setResult(CommandResult::RESULT_ERROR);
            $result->setMessage('Unable to disconnect from Mollie account.');
            $result->setData(['success' => false]);

            return $result;
        }

        $result->setResult(CommandResult::RESULT_SUCCESS);
        $result->setMessage('Successfully logged out of Mollie account');
        $result->setData(
            [
                'success'  => true,
                'notBound' => $disconnected === PaymentConnectMiddlewareService::NOT_BOUND,
            ]
        );

        return $result;
    }
}
