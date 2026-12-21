<?php

namespace AmeliaBooking\Application\Commands\User;

use AmeliaBooking\Domain\Common\Exceptions\AuthorizationException;
use AmeliaBooking\Domain\Common\Exceptions\InvalidArgumentException;
use AmeliaBooking\Domain\Entity\Entities;
use AmeliaBooking\Application\Commands\CommandResult;
use AmeliaBooking\Application\Commands\CommandHandler;
use AmeliaBooking\Application\Common\Exceptions\AccessDeniedException;
use AmeliaBooking\Application\Services\Settings\SecretSettings;
use AmeliaBooking\Application\Services\User\UserApplicationService;
use AmeliaBooking\Domain\Entity\User\AbstractUser;
use AmeliaBooking\Domain\ValueObjects\String\Email;
use Exception;

/**
 * Class GetCurrentUserCommandHandler
 *
 * @package AmeliaBooking\Application\Commands\User
 */
class GetCurrentUserCommandHandler extends CommandHandler
{
    /** Fields of a customer record returned to the customer. */
    private const CUSTOMER_FIELDS = [
        'id',
        'externalId',
        'type',
        'firstName',
        'lastName',
        'email',
        'phone',
        'countryPhoneIso',
        'birthday',
        'translations',
        'customFields',
    ];

    /**
     * @param GetCurrentUserCommand $command
     *
     * @return CommandResult
     * @throws InvalidArgumentException
     * @throws AccessDeniedException
     * @throws Exception
     */
    public function handle(GetCurrentUserCommand $command): CommandResult
    {
        $result = new CommandResult();

        $this->checkMandatoryFields($command);

        if ($command->getToken()) {
            try {
                /** @var AbstractUser $user */
                $user = $command->authorize(AbstractUser::USER_ROLE_CUSTOMER);
            } catch (AuthorizationException $e) {
                $user = null;
            } catch (AccessDeniedException $e) {
                $user = null;
            }
        } else {
            /** @var AbstractUser $user */
            $user = $this->getContainer()->get('logged.in.user');
        }

        /** @var UserApplicationService $userAS */
        $userAS = $this->getContainer()->get('application.user.service');

        // Admins and managers may read every customer. Nobody else is matched to a customer by e-mail:
        // a WordPress user can change the account e-mail at will, so it does not prove who owns the record.
        $isAdminOrManager = $userAS->isAdminOrManager($user);

        if ($isAdminOrManager && $user->getEmail()) {
            $customer = $this->getContainer()->get('domain.users.repository')->getByEmail($user->getEmail()->getValue());

            if ($customer && $customer->getType() === AbstractUser::USER_ROLE_CUSTOMER) {
                $user = $customer;
            }
        }

        if ($user && $user->getType() === 'customer' && !!$user->getExternalId() && !$user->getEmail()->getValue()) {
            $wpUser = wp_get_current_user();
            $user->setEmail(new Email($wpUser->user_email));
        }

        $userArray = $user ? $user->toArray() : null;

        // A customer gets only what the booking forms read. The rest of the record is for staff (note, status, ...).
        // The hooks still get the whole record, and a key a filter adds stays in the response.
        $staffFields = $userArray && !$isAdminOrManager && $user->getType() === AbstractUser::USER_ROLE_CUSTOMER
            ? array_diff_key($userArray, array_flip(self::CUSTOMER_FIELDS))
            : [];

        $userArray = apply_filters('amelia_get_current_user_filter', $userArray);

        do_action('amelia_get_current_user', $userArray);

        if ($staffFields && is_array($userArray)) {
            $userArray = array_diff_key($userArray, $staffFields);
        }

        $userArray = SecretSettings::forProviderResponse($userArray);

        $result->setResult(CommandResult::RESULT_SUCCESS);
        $result->setMessage('Successfully retrieved current user');
        $result->setData(
            [
                Entities::USER => $userArray,
            ]
        );

        return $result;
    }
}
