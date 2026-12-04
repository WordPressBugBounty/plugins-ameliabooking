<?php

namespace AmeliaBooking\Application\Commands\Mollie;

use AmeliaBooking\Application\Commands\CommandHandler;
use AmeliaBooking\Application\Commands\CommandResult;
use AmeliaBooking\Application\Common\Exceptions\AccessDeniedException;
use AmeliaBooking\Domain\Entity\Entities;
use AmeliaBooking\Infrastructure\Services\Payment\MollieService;
use AmeliaBooking\Infrastructure\Services\Payment\PaymentConnectLivemode;

/**
 * Class GetMollieAuthURLCommandHandler
 *
 * @package AmeliaBooking\Application\Commands\Mollie
 */
class GetMollieAuthURLCommandHandler extends CommandHandler
{
    /**
     * @param GetMollieAuthURLCommand $command
     *
     * @return CommandResult
     * @throws AccessDeniedException
     */
    public function handle(GetMollieAuthURLCommand $command): CommandResult
    {
        if (!$this->getContainer()->getPermissionsService()->currentUserCanWrite(Entities::SETTINGS)) {
            throw new AccessDeniedException('You are not allowed to write settings.');
        }

        $result = new CommandResult();

        /** @var MollieService $mollieService */
        $mollieService = $this->container->get('infrastructure.payment.mollie.service');

        $authUrl = $mollieService->getAuthUrl(
            PaymentConnectLivemode::parseTestModeFromRequestField($command->getField('testMode'))
        );

        $result->setResult(CommandResult::RESULT_SUCCESS);
        $result->setMessage('Successfully retrieved mollie authorization URL');
        $result->setData(
            [
                'authUrl' => filter_var($authUrl, FILTER_SANITIZE_URL)
            ]
        );

        return $result;
    }
}
