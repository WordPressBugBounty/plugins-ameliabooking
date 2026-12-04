<?php

namespace AmeliaBooking\Application\Commands\User\Customer;

use AmeliaBooking\Application\Commands\CommandHandler;
use AmeliaBooking\Application\Commands\CommandResult;
use AmeliaBooking\Application\Common\Exceptions\AccessDeniedException;
use AmeliaBooking\Application\Services\User\UserApplicationService;
use AmeliaBooking\Domain\Common\Exceptions\InvalidArgumentException;
use AmeliaBooking\Domain\Collection\Collection;
use AmeliaBooking\Domain\Entity\Entities;
use AmeliaBooking\Domain\Entity\User\AbstractUser;
use AmeliaBooking\Domain\Services\Settings\SettingsService;
use AmeliaBooking\Infrastructure\Common\Exceptions\NotFoundException;
use AmeliaBooking\Infrastructure\Common\Exceptions\QueryExecutionException;
use AmeliaBooking\Infrastructure\Repository\User\UserRepository;

/**
 * Class UpdateCustomerNoteCommandHandler
 *
 * @package AmeliaBooking\Application\Commands\User\Customer
 */
class UpdateCustomerNoteCommandHandler extends CommandHandler
{
    /**
     * @param UpdateCustomerNoteCommand $command
     *
     * @return CommandResult
     *
     * @throws InvalidArgumentException
     * @throws NotFoundException
     * @throws QueryExecutionException
     * @throws AccessDeniedException
     */
    public function handle(UpdateCustomerNoteCommand $command): CommandResult
    {
        $result = new CommandResult();

        /** @var UserApplicationService $userAS */
        $userAS = $this->getContainer()->get('application.user.service');

        /** @var UserRepository $userRepository */
        $userRepository = $this->getContainer()->get('domain.users.repository');

        /** @var SettingsService $settingsService */
        $settingsService = $this->container->get('domain.settings.service');

        /** @var AbstractUser|null $provider */
        $provider = null;

        if (
            !$command->getPermissionService()->currentUserCanWrite(Entities::CUSTOMERS) &&
            !$userAS->canProviderWriteCustomers($command->getPermissionService()->getCurrentUser())
        ) {
            if ($command->getToken()) {
                $provider = $command->getCabinetType() === 'provider'
                    ? $userAS->getAuthenticatedUser($command->getToken(), false, 'providerCabinet')
                    : null;

                $oldUser = $provider === null
                    ? $userAS->getAuthenticatedUser($command->getToken(), false, 'customerCabinet')
                    : $userRepository->getById($command->getArg('id'));

                if (
                    $provider === null &&
                    ($oldUser === null || $oldUser->getId()->getValue() !== intval($command->getArg('id')))
                ) {
                    $result->setResult(CommandResult::RESULT_ERROR);
                    $result->setMessage('Could not retrieve user');
                    $result->setData(['reauthorize' => true]);

                    return $result;
                }

                if ($provider !== null && $oldUser === null) {
                    $result->setResult(CommandResult::RESULT_ERROR);
                    $result->setMessage('Could not retrieve user');

                    return $result;
                }
            } else {
                throw new AccessDeniedException('You are not allowed to perform this action!');
            }
        } else {
            $oldUser = $userRepository->getById($command->getArg('id'));
            if ($oldUser === null) {
                $result->setResult(CommandResult::RESULT_ERROR);
                $result->setMessage('Could not retrieve user');
                return $result;
            }
        }

        /** @var AbstractUser $currentUser */
        $currentUser = $this->container->get('logged.in.user');

        $customerId = (int)$command->getArg('id');
        $note       = $command->getField('note');

        if (
            ($provider !== null && $provider->getType() === Entities::PROVIDER) ||
            ($currentUser !== null && $currentUser->getType() === Entities::PROVIDER)
        ) {
            $providerId = $provider !== null ? $provider->getId()->getValue() : $currentUser->getId()->getValue();

            $rolesSettings = $settingsService->getCategorySettings('roles');

            if (empty($rolesSettings['allowWriteCustomers'])) {
                throw new AccessDeniedException('You are not allowed to read user');
            }

            if (empty($rolesSettings['allowReadAllCustomers'])) {
                /** @var Collection $providerCustomers */
                $providerCustomers = $userRepository->getProviderAllowedCustomers(
                    $providerId
                );

                $allowedCustomersIds = $providerCustomers->keys();

                if (!in_array($customerId, $allowedCustomersIds)) {
                    throw new AccessDeniedException('You are not allowed to read user');
                }
            }
        }

        $userRepository->beginTransaction();

        try {
            $userRepository->updateFieldById($customerId, $note, 'note');
        } catch (QueryExecutionException $e) {
            $userRepository->rollback();
            throw $e;
        }

        $userRepository->commit();

        $result->setResult(CommandResult::RESULT_SUCCESS);
        $result->setMessage('Successfully updated customer note');
        $result->setData([]);

        return $result;
    }
}
