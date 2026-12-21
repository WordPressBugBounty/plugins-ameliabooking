<?php

namespace AmeliaBooking\Application\Commands\Square;

use AmeliaBooking\Application\Commands\CommandHandler;
use AmeliaBooking\Application\Commands\CommandResult;
use AmeliaBooking\Application\Common\Exceptions\AccessDeniedException;
use AmeliaBooking\Domain\Common\Exceptions\InvalidArgumentException;
use AmeliaBooking\Domain\Services\Settings\SettingsService;
use AmeliaBooking\Infrastructure\Common\Exceptions\NotFoundException;
use AmeliaBooking\Infrastructure\Common\Exceptions\QueryExecutionException;
use AmeliaBooking\Infrastructure\Services\Middleware\MiddlewareConnectService;
use AmeliaBooking\Infrastructure\Services\Payment\SquareService;
use Slim\Exception\ContainerException;

/**
 * Class DisconnectFromSquareAccountCommandHandler
 *
 * @package AmeliaBooking\Application\Commands\Square
 */
class DisconnectFromSquareAccountCommandHandler extends CommandHandler
{
    /**
     * @param DisconnectFromSquareAccountCommand $command
     *
     * @return CommandResult
     * @throws AccessDeniedException
     * @throws NotFoundException
     * @throws QueryExecutionException
     * @throws ContainerException
     * @throws InvalidArgumentException
     * @throws \Exception
     */
    public function handle(DisconnectFromSquareAccountCommand $command): CommandResult
    {
        /** @var MiddlewareConnectService $connectService */
        $connectService = $this->container->get('infrastructure.middleware.connect.service');

        $verified = $connectService->verifySquareWebhook(
            '/square/disconnect',
            $command->getField('data'),
            $command->getField('merchant_id'),
            $command->getField('event_id'),
            $command->getField('timestamp'),
            $command->getField('webhook_signature'),
            true
        );

        $result = new CommandResult();

        if ($verified['duplicate']) {
            $result->setResult(CommandResult::RESULT_SUCCESS);
            $result->setMessage('Duplicate webhook event ignored.');
            $result->setData(['success' => true, 'duplicate' => true]);

            return $result;
        }

        /** @var SquareService $squareService */
        $squareService = $this->container->get('infrastructure.payment.square.service');

        /** @var SettingsService $settingsService */
        $settingsService = $this->container->get('domain.settings.service');

        if (
            !empty($settingsService->getCategorySettings('payments')['square']['accessToken']) &&
            !$squareService->disconnectAccount(true)
        ) {
            $result->setResult(CommandResult::RESULT_ERROR);
            $result->setMessage('Unable to disconnect from Square account.');
            $result->setData(['success' => false]);

            return $result;
        }

        $connectService->markSquareWebhookProcessed('/square/disconnect', $verified['eventId']);

        $result->setResult(CommandResult::RESULT_SUCCESS);
        $result->setMessage('Successfully logged out of Square account');
        $result->setData(['success' => true]);

        return $result;
    }
}
