<?php

namespace AmeliaBooking\Application\Commands\User\Customer;

use AmeliaBooking\Application\Common\Exceptions\AccessDeniedException;
use AmeliaBooking\Application\Services\User\CustomerApplicationService;
use AmeliaBooking\Application\Services\User\UserApplicationService;
use AmeliaBooking\Domain\Common\Exceptions\InvalidArgumentException;
use AmeliaBooking\Domain\Entity\Entities;
use AmeliaBooking\Domain\Entity\User\AbstractUser;
use AmeliaBooking\Domain\Services\Settings\SettingsService;
use AmeliaBooking\Domain\ValueObjects\String\Email;
use AmeliaBooking\Application\Commands\CommandResult;
use AmeliaBooking\Application\Commands\CommandHandler;

/**
 * Class AddCustomerCommandHandler
 *
 * @package AmeliaBooking\Application\Commands\User\Customer
 */
class AddCustomerCommandHandler extends CommandHandler
{
    public $mandatoryFields = [
        'firstName',
        'lastName',
        'email'
    ];

    /**
     * @param AddCustomerCommand $command
     *
     * @return CommandResult
     * @throws \Slim\Exception\ContainerValueNotFoundException
     * @throws AccessDeniedException
     * @throws InvalidArgumentException
     * @throws \AmeliaBooking\Infrastructure\Common\Exceptions\QueryExecutionException
     */
    public function handle(AddCustomerCommand $command): CommandResult
    {
        /** @var CommandResult $result */
        $result = new CommandResult();

        /** @var UserApplicationService $userAS */
        $userAS = $this->getContainer()->get('application.user.service');

        if (
            !$command->getPermissionService()->currentUserCanWrite(Entities::CUSTOMERS) &&
            !$userAS->canProviderWriteCustomers($command->getPermissionService()->getCurrentUser())
        ) {
            if ($command->getToken()) {
                /** @var AbstractUser|null $tokenUser */
                $tokenUser = $userAS->getAuthenticatedUser($command->getToken(), false, 'providerCabinet');

                if ($tokenUser === null) {
                    $result->setResult(CommandResult::RESULT_ERROR);
                    $result->setMessage('Could not retrieve user');
                    $result->setData(
                        [
                            'reauthorize' => true
                        ]
                    );

                    return $result;
                }

                /** @var SettingsService $settingsDS */
                $settingsDS = $this->container->get('domain.settings.service');

                if (
                    $tokenUser->getType() === AbstractUser::USER_ROLE_PROVIDER &&
                    !$settingsDS->getSetting('roles', 'allowWriteCustomers')
                ) {
                    throw new AccessDeniedException('You are not allowed to perform this action!');
                }
            } else {
                throw new AccessDeniedException('You are not allowed to perform this action!');
            }
        }

        /** @var CustomerApplicationService $customerAS */
        $customerAS = $this->container->get('application.user.customer.service');

        try {
            $this->checkMandatoryFields($command);
        } catch (InvalidArgumentException $e) {
            return $this->getInvalidParametersResult($e->getMessage());
        }

        $firstName = is_string($command->getField('firstName')) ? trim($command->getField('firstName')) : '';
        $lastName  = is_string($command->getField('lastName')) ? trim($command->getField('lastName')) : '';
        $email     = is_string($command->getField('email')) ? trim($command->getField('email')) : '';

        if (
            $firstName === '' ||
            $lastName === '' ||
            (
                $email !== '' &&
                (strlen($email) > Email::MAX_LENGTH || !filter_var($email, FILTER_VALIDATE_EMAIL, FILTER_FLAG_EMAIL_UNICODE))
            )
        ) {
            return $this->getInvalidParametersResult('Invalid customer data');
        }

        $command->setField('firstName', $firstName);
        $command->setField('lastName', $lastName);
        $command->setField('email', $email);

        if (!$userAS->isValidExternalIdInput($command->getField('externalId'))) {
            $result->setResult(CommandResult::RESULT_CONFLICT);
            $result->setMessage('Invalid externalId.');
            $result->setData([]);

            return $result;
        }

        if (in_array($command->getField('externalId'), [-1, '-1'], true)) {
            $command->setField('externalId', null);
        }

        $userData = $command->getFields();

        $userData = apply_filters('amelia_before_customer_added_filter', $userData);

        do_action('amelia_before_customer_added', $userData);

        $response = $customerAS->createCustomer($userData, $command->getApiKeyCaller());

        do_action('amelia_after_customer_added', $response ? $response->getData() : null);

        return $response;
    }
}
