<?php

/**
 * @copyright © Melograno Ventures. All rights reserved.
 * @licence   See LICENCE.md for license details.
 */

declare(strict_types=1);

namespace AmeliaBooking\Infrastructure\WP\MCP\Support;

use AmeliaBooking\Application\Controller\Bookable\Extra\AddExtraController;
use AmeliaBooking\Application\Controller\Bookable\Extra\GetExtrasController;
use AmeliaBooking\Application\Controller\Bookable\Extra\UpdateExtraController;
use AmeliaBooking\Application\Controller\Calendar\DeleteBlockTimeController;
use AmeliaBooking\Application\Controller\Calendar\ManageCalendarBlockTimeController;
use AmeliaBooking\Application\Controller\Coupon\AddCouponController;
use AmeliaBooking\Application\Controller\Coupon\GetCouponsController;
use AmeliaBooking\Application\Controller\Location\AddLocationController;
use AmeliaBooking\Application\Controller\Location\GetLocationsController;
use AmeliaBooking\Application\Controller\Location\UpdateLocationController;
use AmeliaBooking\Application\Controller\Settings\GetSettingsController;
use AmeliaBooking\Application\Controller\Settings\UpdateSettingsController;
use AmeliaBooking\Domain\Entity\Entities;
use AmeliaBooking\Domain\Entity\User\AbstractUser;
use AmeliaBooking\Domain\ValueObjects\Number\Integer\Id;
use AmeliaBooking\Infrastructure\Licence\Licence;
use AmeliaBooking\Infrastructure\Licence\LicenceConstants;
use AmeliaBooking\Infrastructure\WP\SettingsService\SettingsStorage;
use Throwable;

class McpPermissions
{
    /** @var array<string, int> */
    private const LICENCE_HIERARCHY = array(
        LicenceConstants::LITE      => 1,
        LicenceConstants::STARTER   => 2,
        LicenceConstants::BASIC     => 3,
        LicenceConstants::PRO       => 4,
        LicenceConstants::DEVELOPER => 5,
    );

    /** @var array<string, string> */
    private const FEATURE_LICENCE_REQUIREMENTS = array(
        'apis'                    => LicenceConstants::DEVELOPER,
        'whiteLabel'              => LicenceConstants::DEVELOPER,
        'appleCalendar'           => LicenceConstants::BASIC,
        'barion'                  => LicenceConstants::BASIC,
        'buddyboss'               => LicenceConstants::BASIC,
        'cart'                    => LicenceConstants::PRO,
        'coupons'                 => LicenceConstants::STARTER,
        'customFields'            => LicenceConstants::BASIC,
        'customNotifications'     => LicenceConstants::BASIC,
        'customPricing'           => LicenceConstants::BASIC,
        'depositPayment'          => LicenceConstants::BASIC,
        'employeeBadge'           => LicenceConstants::BASIC,
        'eTickets'                => LicenceConstants::PRO,
        'extras'                  => LicenceConstants::STARTER,
        'facebookPixel'           => LicenceConstants::STARTER,
        'facebookSocialLogin'     => LicenceConstants::BASIC,
        'googleAnalytics'         => LicenceConstants::STARTER,
        'googleCalendar'          => LicenceConstants::BASIC,
        'googleSocialLogin'       => LicenceConstants::BASIC,
        'invoices'                => LicenceConstants::BASIC,
        'lessonSpace'             => LicenceConstants::STARTER,
        'locations'               => LicenceConstants::BASIC,
        'mailchimp'               => LicenceConstants::BASIC,
        'mobileApp'               => LicenceConstants::PRO,
        'mollie'                  => LicenceConstants::BASIC,
        'mycred'                  => LicenceConstants::BASIC,
        'noShowTag'               => LicenceConstants::BASIC,
        'outlookCalendar'         => LicenceConstants::BASIC,
        'packages'                => LicenceConstants::PRO,
        'payPal'                  => LicenceConstants::BASIC,
        'ratingsReviews'          => LicenceConstants::PRO,
        'razorpay'                => LicenceConstants::BASIC,
        'recaptcha'               => LicenceConstants::STARTER,
        'recurringAppointments'   => LicenceConstants::BASIC,
        'recurringEvents'         => LicenceConstants::BASIC,
        'resources'               => LicenceConstants::PRO,
        'square'                  => LicenceConstants::LITE,
        'stripe'                  => LicenceConstants::BASIC,
        'tax'                     => LicenceConstants::BASIC,
        'tickets'                 => LicenceConstants::BASIC,
        'timezones'               => LicenceConstants::BASIC,
        'waitingList'             => LicenceConstants::PRO,
        'waitingListAppointments' => LicenceConstants::PRO,
        'wc'                      => LicenceConstants::BASIC,
        'webhooks'                => LicenceConstants::BASIC,
        'whatsapp'                => LicenceConstants::PRO,
        'zoom'                    => LicenceConstants::BASIC,
    );

    /** @var array<int, string> */
    private const NON_TOGGLEABLE_FEATURES = array('locations');

    /**
     * Test-only licence override (null in production, delegating to Amelia's Licence service).
     *
     * @var string|null
     */
    private static $licenceOverride = null;

    public static function setLicenceOverride(?string $licence): void
    {
        self::$licenceOverride = $licence;
    }

    public static function getLicenceOverride(): ?string
    {
        return self::$licenceOverride;
    }

    public static function hasLicenseAccess(string $requiredLicence): bool
    {
        if (self::$licenceOverride !== null) {
            if (
                !isset(self::LICENCE_HIERARCHY[self::$licenceOverride])
                || !isset(self::LICENCE_HIERARCHY[$requiredLicence])
            ) {
                return self::$licenceOverride === $requiredLicence;
            }

            return self::LICENCE_HIERARCHY[self::$licenceOverride] >= self::LICENCE_HIERARCHY[$requiredLicence];
        }

        return (bool) Licence::hasLicenseAccess($requiredLicence);
    }

    public static function hasFeatureLicenseAccess(string $featureCode): bool
    {
        if (self::$licenceOverride !== null) {
            if (!isset(self::FEATURE_LICENCE_REQUIREMENTS[$featureCode])) {
                return true;
            }

            return self::hasLicenseAccess(self::FEATURE_LICENCE_REQUIREMENTS[$featureCode]);
        }

        return (bool) Licence::hasFeatureAccess($featureCode);
    }

    /**
     * Check whether a feature is both permitted by the active Amelia licence AND enabled in Settings.
     */
    public static function isFeatureAvailable(string $featureCode): bool
    {
        if (!self::hasFeatureLicenseAccess($featureCode)) {
            return false;
        }

        if (in_array($featureCode, self::NON_TOGGLEABLE_FEATURES, true)) {
            return true;
        }

        try {
            $container = McpApplicationInvoker::peekContainer();
            if ($container !== null) {
                if (!$container->has('domain.settings.service')) {
                    return true;
                }

                $settingsService = $container->get('domain.settings.service');
                $featureSettings = $settingsService->getSetting('featuresIntegrations', $featureCode);

                if (is_array($featureSettings) && array_key_exists('enabled', $featureSettings)) {
                    return (bool) $featureSettings['enabled'];
                }

                if ($featureCode === 'coupons') {
                    $payments = $settingsService->getCategorySettings('payments');
                    if (is_array($payments) && array_key_exists('coupons', $payments)) {
                        return (bool) $payments['coupons'];
                    }
                }

                return true;
            }

            if (defined('ABSPATH')) {
                $saved = SettingsStorage::getSavedSettings();
                if (
                    is_array($saved)
                    && isset($saved['featuresIntegrations'][$featureCode])
                    && is_array($saved['featuresIntegrations'][$featureCode])
                    && array_key_exists('enabled', $saved['featuresIntegrations'][$featureCode])
                ) {
                    return (bool) $saved['featuresIntegrations'][$featureCode]['enabled'];
                }

                if (
                    $featureCode === 'coupons'
                    && is_array($saved)
                    && isset($saved['payments'])
                    && is_array($saved['payments'])
                    && array_key_exists('coupons', $saved['payments'])
                ) {
                    return (bool) $saved['payments']['coupons'];
                }
            }
        } catch (Throwable $e) {
            return false;
        }

        return true;
    }

    public static function isLocationsAvailable(): bool
    {
        return self::isFeatureAvailable('locations')
            && class_exists(GetLocationsController::class);
    }

    public static function isCouponsAvailable(): bool
    {
        return self::isFeatureAvailable('coupons')
            && class_exists(GetCouponsController::class);
    }

    public static function isExtrasAvailable(): bool
    {
        return self::isFeatureAvailable('extras')
            && class_exists(GetExtrasController::class);
    }

    public static function isDepositAvailable(): bool
    {
        return self::isFeatureAvailable('depositPayment');
    }

    public static function isRecurringEventsAvailable(): bool
    {
        return self::isFeatureAvailable('recurringEvents');
    }

    public static function isTimezonesAvailable(): bool
    {
        return self::isFeatureAvailable('timezones');
    }

    public static function isNoShowAvailable(): bool
    {
        return self::isFeatureAvailable('noShowTag');
    }

    public static function isMultipleEmployeesAvailable(): bool
    {
        return self::hasLicenseAccess(LicenceConstants::STARTER);
    }

    public static function isStarterAvailable(): bool
    {
        return self::hasLicenseAccess(LicenceConstants::STARTER);
    }

    public static function getCurrentUser(): ?AbstractUser
    {
        try {
            $user = McpApplicationInvoker::getContainer()->get('logged.in.user');

            return $user instanceof AbstractUser ? $user : null;
        } catch (Throwable $e) {
            return null;
        }
    }

    public static function getCurrentAmeliaUserId(): ?int
    {
        $user = self::getCurrentUser();
        if ($user === null) {
            return null;
        }

        /** @var Id|null $idObj */
        $idObj = $user->getId();
        if ($idObj === null) {
            return null;
        }

        $id = (int) $idObj->getValue();

        return $id > 0 ? $id : null;
    }

    /**
     * Matches UserApplicationService::isAmeliaUser():
     * Admin and Manager roles are always valid Amelia users; Provider and Customer WP users
     * must be linked to an actual Amelia user entity ($user->getId() !== null).
     */
    public static function isAuthorizedAmeliaUser(): bool
    {
        if (get_current_user_id() <= 0) {
            return false;
        }

        $user = self::getCurrentUser();
        if ($user === null) {
            return false;
        }

        $type = $user->getType();
        if ($type === AbstractUser::USER_ROLE_ADMIN || $type === AbstractUser::USER_ROLE_MANAGER) {
            return true;
        }

        return self::getCurrentAmeliaUserId() !== null;
    }

    public static function isCustomer(): bool
    {
        $currentUser = self::getCurrentUser();

        return $currentUser !== null && $currentUser->getType() === AbstractUser::USER_ROLE_CUSTOMER;
    }

    public static function isProvider(): bool
    {
        $currentUser = self::getCurrentUser();

        return $currentUser !== null && $currentUser->getType() === AbstractUser::USER_ROLE_PROVIDER;
    }

    public static function getRoleSettingBool(string $key, bool $default = false): bool
    {
        try {
            $container = McpApplicationInvoker::getContainer();
            if (!$container->has('domain.settings.service')) {
                return $default;
            }

            $value = $container->get('domain.settings.service')->getSetting('roles', $key);
            if ($value === null) {
                return $default;
            }

            return (bool) $value;
        } catch (Throwable $e) {
            return $default;
        }
    }

    public static function canReadCategories(): bool
    {
        if (!self::isAuthorizedAmeliaUser() || self::isCustomer()) {
            return false;
        }

        return (bool) McpApplicationInvoker::getContainer()
            ->getPermissionsService()
            ->currentUserCanRead(Entities::SERVICES);
    }

    public static function canWriteCatalog(): bool
    {
        if (!self::isAuthorizedAmeliaUser() || self::isCustomer() || self::isProvider()) {
            return false;
        }

        return (bool) McpApplicationInvoker::getContainer()
            ->getPermissionsService()
            ->currentUserCanWrite(Entities::SERVICES);
    }

    public static function canReadExtras(): bool
    {
        return self::isExtrasAvailable() && self::canListServices();
    }

    public static function canWriteExtras(): bool
    {
        return self::isExtrasAvailable()
            && class_exists(AddExtraController::class)
            && class_exists(UpdateExtraController::class)
            && self::canWriteCatalog();
    }

    public static function canListServices(): bool
    {
        if (!self::isAuthorizedAmeliaUser() || self::isCustomer()) {
            return false;
        }

        if (self::isProvider()) {
            return true;
        }

        return (bool) McpApplicationInvoker::getContainer()
            ->getPermissionsService()
            ->currentUserCanRead(Entities::SERVICES);
    }

    public static function canCheckAvailability(): bool
    {
        if (self::canListServices()) {
            return true;
        }

        // Linked customers with rescheduling enabled need slot checks before rescheduling.
        return self::isCustomer() && self::canRescheduleAppointments();
    }

    public static function canReadLocations(): bool
    {
        if (!self::isLocationsAvailable() || !self::isAuthorizedAmeliaUser() || self::isCustomer()) {
            return false;
        }

        return (bool) McpApplicationInvoker::getContainer()
            ->getPermissionsService()
            ->currentUserCanRead(Entities::LOCATIONS);
    }

    public static function canWriteLocations(): bool
    {
        if (
            !self::isLocationsAvailable()
            || !class_exists(AddLocationController::class)
            || !class_exists(UpdateLocationController::class)
            || !self::isAuthorizedAmeliaUser()
            || self::isCustomer()
            || self::isProvider()
        ) {
            return false;
        }

        return (bool) McpApplicationInvoker::getContainer()
            ->getPermissionsService()
            ->currentUserCanWrite(Entities::LOCATIONS);
    }

    public static function canReadEmployees(): bool
    {
        if (!self::isAuthorizedAmeliaUser() || self::isCustomer()) {
            return false;
        }

        return (bool) McpApplicationInvoker::getContainer()
            ->getPermissionsService()
            ->currentUserCanRead(Entities::EMPLOYEES);
    }

    public static function canWriteEmployees(): bool
    {
        if (!self::isAuthorizedAmeliaUser() || self::isCustomer() || self::isProvider()) {
            return false;
        }

        $permissions = McpApplicationInvoker::getContainer()->getPermissionsService();

        return (bool) $permissions->currentUserCanWrite(Entities::EMPLOYEES)
            && (bool) $permissions->currentUserCanWriteOthers(Entities::EMPLOYEES);
    }

    public static function canUpdateEmployeeProfile(): bool
    {
        if (!self::isAuthorizedAmeliaUser() || self::isCustomer()) {
            return false;
        }

        if (self::canWriteEmployees()) {
            return true;
        }

        if (self::isProvider()) {
            return (bool) McpApplicationInvoker::getContainer()
                ->getPermissionsService()
                ->currentUserCanWrite(Entities::EMPLOYEES);
        }

        return false;
    }

    public static function canConfigureServices(): bool
    {
        if (!self::isAuthorizedAmeliaUser() || self::isCustomer()) {
            return false;
        }

        if (self::canWriteEmployees()) {
            return true;
        }

        if (self::isProvider() && self::getRoleSettingBool('allowConfigureServices', false)) {
            return (bool) McpApplicationInvoker::getContainer()
                ->getPermissionsService()
                ->currentUserCanWrite(Entities::EMPLOYEES);
        }

        return false;
    }

    public static function canConfigureSchedule(): bool
    {
        if (!self::isAuthorizedAmeliaUser() || self::isCustomer()) {
            return false;
        }

        if (self::canWriteEmployees()) {
            return true;
        }

        if (self::isProvider() && self::getRoleSettingBool('allowConfigureSchedule', false)) {
            return (bool) McpApplicationInvoker::getContainer()
                ->getPermissionsService()
                ->currentUserCanWrite(Entities::EMPLOYEES);
        }

        return false;
    }

    public static function canConfigureDaysOff(): bool
    {
        if (!self::isAuthorizedAmeliaUser() || self::isCustomer()) {
            return false;
        }

        if (self::canWriteEmployees()) {
            return true;
        }

        if (self::isProvider() && self::getRoleSettingBool('allowConfigureDaysOff', false)) {
            return (bool) McpApplicationInvoker::getContainer()
                ->getPermissionsService()
                ->currentUserCanWrite(Entities::EMPLOYEES);
        }

        return false;
    }

    public static function canConfigureSpecialDays(): bool
    {
        if (!self::isAuthorizedAmeliaUser() || self::isCustomer()) {
            return false;
        }

        if (self::canWriteEmployees()) {
            return true;
        }

        if (self::isProvider() && self::getRoleSettingBool('allowConfigureSpecialDays', false)) {
            return (bool) McpApplicationInvoker::getContainer()
                ->getPermissionsService()
                ->currentUserCanWrite(Entities::EMPLOYEES);
        }

        return false;
    }

    /**
     * In Amelia Lite, only 1 non-disabled employee is allowed (matching EmployeesPage.vue & ProviderRepository).
     * Once at least 1 employee exists in Lite, adding additional employees is locked and must not be exposed.
     */
    public static function canAddEmployee(): bool
    {
        if (!self::canWriteEmployees()) {
            return false;
        }

        if (self::isMultipleEmployeesAvailable()) {
            return true;
        }

        return self::getActiveProviderCount() === 0;
    }

    public static function getActiveProviderCount(): int
    {
        try {
            $container = McpApplicationInvoker::getContainer();
            if (!$container->has('domain.users.providers.repository')) {
                return 0;
            }

            return (int) $container->get('domain.users.providers.repository')->getCount(array());
        } catch (Throwable $e) {
            return 0;
        }
    }

    public static function canListCustomers(): bool
    {
        if (!self::isAuthorizedAmeliaUser() || self::isCustomer()) {
            return false;
        }

        if (self::isProvider()) {
            return true;
        }

        return (bool) McpApplicationInvoker::getContainer()
            ->getPermissionsService()
            ->currentUserCanRead(Entities::CUSTOMERS);
    }

    public static function canReadCustomerDetails(): bool
    {
        if (!self::isAuthorizedAmeliaUser() || self::isCustomer() || self::isProvider()) {
            return false;
        }

        return (bool) McpApplicationInvoker::getContainer()
            ->getPermissionsService()
            ->currentUserCanRead(Entities::CUSTOMERS);
    }

    public static function canWriteCustomers(): bool
    {
        if (!self::isAuthorizedAmeliaUser() || self::isCustomer()) {
            return false;
        }

        $container   = McpApplicationInvoker::getContainer();
        $permissions = $container->getPermissionsService();

        if ($permissions->currentUserCanWrite(Entities::CUSTOMERS)) {
            return true;
        }

        if (self::isProvider()) {
            if ($container->has('application.user.service')) {
                return (bool) $container->get('application.user.service')
                    ->canProviderWriteCustomers(self::getCurrentUser());
            }

            return self::getRoleSettingBool('allowWriteCustomers', false);
        }

        return false;
    }

    public static function canReadCoupons(): bool
    {
        if (!self::isCouponsAvailable() || !self::isAuthorizedAmeliaUser() || self::isCustomer()) {
            return false;
        }

        return (bool) McpApplicationInvoker::getContainer()
            ->getPermissionsService()
            ->currentUserCanRead(Entities::COUPONS);
    }

    public static function canWriteCoupons(): bool
    {
        if (
            !self::isCouponsAvailable()
            || !class_exists(AddCouponController::class)
            || !self::isAuthorizedAmeliaUser()
            || self::isCustomer()
            || self::isProvider()
        ) {
            return false;
        }

        return (bool) McpApplicationInvoker::getContainer()
            ->getPermissionsService()
            ->currentUserCanWrite(Entities::COUPONS);
    }

    public static function canReadAppointments(): bool
    {
        if (!self::isAuthorizedAmeliaUser()) {
            return false;
        }

        return (bool) McpApplicationInvoker::getContainer()
            ->getPermissionsService()
            ->currentUserCanRead(Entities::APPOINTMENTS);
    }

    public static function canWriteAppointments(): bool
    {
        if (!self::isAuthorizedAmeliaUser() || self::isCustomer()) {
            return false;
        }

        if (self::isProvider() && !self::getRoleSettingBool('allowWriteAppointments', false)) {
            return false;
        }

        return (bool) McpApplicationInvoker::getContainer()
            ->getPermissionsService()
            ->currentUserCanWrite(Entities::APPOINTMENTS);
    }

    public static function canRescheduleAppointments(): bool
    {
        if (!self::isAuthorizedAmeliaUser()) {
            return false;
        }

        if (self::isCustomer() && !self::getRoleSettingBool('allowCustomerReschedule', false)) {
            return false;
        }

        $permissions = McpApplicationInvoker::getContainer()->getPermissionsService();

        return (bool) $permissions->currentUserCanWriteTime(Entities::APPOINTMENTS)
            || (bool) $permissions->currentUserCanWrite(Entities::APPOINTMENTS);
    }

    public static function canUpdateAppointmentStatus(): bool
    {
        if (!self::isAuthorizedAmeliaUser() || self::isCustomer()) {
            return false;
        }

        $permissions = McpApplicationInvoker::getContainer()->getPermissionsService();

        return (bool) $permissions->currentUserCanWriteStatus(Entities::APPOINTMENTS)
            || (bool) $permissions->currentUserCanWrite(Entities::APPOINTMENTS);
    }

    public static function canCancelBookings(): bool
    {
        if (!self::isAuthorizedAmeliaUser() || self::isCustomer()) {
            return false;
        }

        $permissions = McpApplicationInvoker::getContainer()->getPermissionsService();

        return (bool) $permissions->currentUserCanWrite(Entities::APPOINTMENTS)
            || self::canWriteEvents();
    }

    public static function canReadBlockTimes(): bool
    {
        if (!self::isAuthorizedAmeliaUser() || self::isCustomer()) {
            return false;
        }

        $permissions = McpApplicationInvoker::getContainer()->getPermissionsService();

        return (bool) $permissions->currentUserCanRead(Entities::CALENDAR)
            || (bool) $permissions->currentUserCanRead(Entities::EMPLOYEES);
    }

    public static function canManageBlockTime(): bool
    {
        if (
            !class_exists(ManageCalendarBlockTimeController::class)
            || !class_exists(DeleteBlockTimeController::class)
            || !self::isAuthorizedAmeliaUser()
            || self::isCustomer()
        ) {
            return false;
        }

        return (bool) McpApplicationInvoker::getContainer()
            ->getPermissionsService()
            ->currentUserCanWrite(Entities::EMPLOYEES);
    }

    public static function canReadEvents(): bool
    {
        if (!self::isAuthorizedAmeliaUser() || self::isCustomer()) {
            return false;
        }

        return (bool) McpApplicationInvoker::getContainer()
            ->getPermissionsService()
            ->currentUserCanRead(Entities::EVENTS);
    }

    public static function canWriteEvents(): bool
    {
        if (!self::isAuthorizedAmeliaUser() || self::isCustomer()) {
            return false;
        }

        if (self::isProvider() && !self::getRoleSettingBool('allowWriteEvents', false)) {
            return false;
        }

        return (bool) McpApplicationInvoker::getContainer()
            ->getPermissionsService()
            ->currentUserCanWrite(Entities::EVENTS);
    }

    public static function canUpdateEventStatus(): bool
    {
        if (!self::isAuthorizedAmeliaUser() || self::isCustomer() || self::isProvider()) {
            return false;
        }

        return (bool) McpApplicationInvoker::getContainer()
            ->getPermissionsService()
            ->currentUserCanWriteStatus(Entities::EVENTS);
    }

    public static function canReadDailyBriefing(): bool
    {
        if (!self::isAuthorizedAmeliaUser() || self::isCustomer()) {
            return false;
        }

        return (bool) McpApplicationInvoker::getContainer()
            ->getPermissionsService()
            ->currentUserCanRead(Entities::APPOINTMENTS);
    }

    public static function canReadDashboard(): bool
    {
        if (!self::isAuthorizedAmeliaUser() || self::isCustomer() || self::isProvider()) {
            return false;
        }

        return (bool) McpApplicationInvoker::getContainer()
            ->getPermissionsService()
            ->currentUserCanRead(Entities::DASHBOARD);
    }

    public static function canReadBookingRulesResource(): bool
    {
        if (!self::isAuthorizedAmeliaUser() || self::isCustomer()) {
            return false;
        }

        $permissions = McpApplicationInvoker::getContainer()->getPermissionsService();

        return (bool) $permissions->currentUserCanRead(Entities::APPOINTMENTS)
            || (bool) $permissions->currentUserCanRead(Entities::SERVICES)
            || (bool) $permissions->currentUserCanRead(Entities::SETTINGS);
    }

    public static function canReadSettings(): bool
    {
        if (
            !class_exists(GetSettingsController::class)
            || !self::isAuthorizedAmeliaUser()
            || self::isCustomer()
            || self::isProvider()
        ) {
            return false;
        }

        return (bool) McpApplicationInvoker::getContainer()
            ->getPermissionsService()
            ->currentUserCanRead(Entities::SETTINGS);
    }

    public static function canWriteSettings(): bool
    {
        if (
            !class_exists(UpdateSettingsController::class)
            || !self::isAuthorizedAmeliaUser()
            || self::isCustomer()
            || self::isProvider()
        ) {
            return false;
        }

        return (bool) McpApplicationInvoker::getContainer()
            ->getPermissionsService()
            ->currentUserCanWrite(Entities::SETTINGS);
    }

    public static function canOnboardBusiness(): bool
    {
        return self::canWriteCatalog() && self::canWriteEmployees();
    }
}
