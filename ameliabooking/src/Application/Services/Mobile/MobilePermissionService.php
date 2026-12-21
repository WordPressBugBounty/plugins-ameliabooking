<?php

/**
 * @copyright © Melograno Ventures. All rights reserved.
 * @licence   See LICENCE.md for license details.
 */

namespace AmeliaBooking\Application\Services\Mobile;

use AmeliaBooking\Domain\Entity\Entities;
use AmeliaBooking\Domain\Entity\User\AbstractUser;
use AmeliaBooking\Domain\Services\Permissions\PermissionsService;
use AmeliaBooking\Domain\Services\Settings\SettingsService;
use AmeliaBooking\Infrastructure\Common\Container;

class MobilePermissionService
{
    /** @var Container */
    private $container;

    public function __construct(Container $container)
    {
        $this->container = $container;
    }

    public function canCreateAppointment(AbstractUser $user): bool
    {
        if ($this->isAdminOrManager($user)) {
            return true;
        }

        if ($user->getType() !== AbstractUser::USER_ROLE_PROVIDER) {
            return false;
        }

        /** @var SettingsService $settingsDS */
        $settingsDS = $this->container->get('domain.settings.service');

        /** @var PermissionsService $permissionsService */
        $permissionsService = $this->container->get('domain.permissions.service');

        return (bool)$settingsDS->getSetting('roles', 'allowWriteAppointments') &&
            $permissionsService->userCanWrite($user, Entities::APPOINTMENTS);
    }

    public function canCreateCustomer(AbstractUser $user): bool
    {
        if ($this->isAdminOrManager($user)) {
            return true;
        }

        if ($user->getType() !== AbstractUser::USER_ROLE_PROVIDER) {
            return false;
        }

        /** @var SettingsService $settingsDS */
        $settingsDS = $this->container->get('domain.settings.service');

        return (bool)$settingsDS->getSetting('roles', 'allowWriteCustomers');
    }

    public function canEditCustomerNote(AbstractUser $user): bool
    {
        return $this->canCreateCustomer($user);
    }

    private function isAdminOrManager(AbstractUser $user): bool
    {
        return $user->getType() === AbstractUser::USER_ROLE_ADMIN ||
            $user->getType() === AbstractUser::USER_ROLE_MANAGER;
    }
}
