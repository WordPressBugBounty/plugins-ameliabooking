<?php

namespace AmeliaBooking\Application\Services\Booking;

use AmeliaBooking\Application\Commands\Command;
use AmeliaBooking\Application\Services\Bookable\BookableApplicationService;
use AmeliaBooking\Application\Services\Mobile\PushNotificationService;
use AmeliaBooking\Application\Services\Notification\EmailNotificationService;
use AmeliaBooking\Application\Services\Notification\SMSNotificationService;
use AmeliaBooking\Application\Services\Notification\AbstractWhatsAppNotificationService;
use AmeliaBooking\Application\Services\Payment\PaymentApplicationService;
use AmeliaBooking\Application\Services\User\UserApplicationService;
use AmeliaBooking\Domain\Collection\Collection;
use AmeliaBooking\Domain\Common\Exceptions\InvalidArgumentException;
use AmeliaBooking\Domain\Entity\Bookable\Service\Category;
use AmeliaBooking\Domain\Entity\Bookable\Service\Service;
use AmeliaBooking\Domain\Entity\Booking\Appointment\Appointment;
use AmeliaBooking\Domain\Entity\Booking\Appointment\CustomerBooking;
use AmeliaBooking\Domain\Entity\Booking\Event\Event;
use AmeliaBooking\Domain\Entity\Entities;
use AmeliaBooking\Domain\Entity\Location\Location;
use AmeliaBooking\Domain\Entity\Payment\Payment;
use AmeliaBooking\Domain\Entity\User\AbstractUser;
use AmeliaBooking\Domain\Entity\User\Customer;
use AmeliaBooking\Domain\Entity\User\Provider;
use AmeliaBooking\Domain\Factory\Bookable\Service\PackageFactory;
use AmeliaBooking\Domain\Factory\Booking\Appointment\AppointmentFactory;
use AmeliaBooking\Domain\Factory\Booking\Appointment\CustomerBookingFactory;
use AmeliaBooking\Domain\Factory\Booking\Event\EventFactory;
use AmeliaBooking\Domain\Factory\User\UserFactory;
use AmeliaBooking\Domain\Services\Api\BasicApiService;
use AmeliaBooking\Domain\Services\DateTime\DateTimeService;
use AmeliaBooking\Domain\Services\Settings\SettingsService;
use AmeliaBooking\Domain\ValueObjects\Number\Integer\Id;
use AmeliaBooking\Domain\ValueObjects\String\BookingStatus;
use AmeliaBooking\Domain\ValueObjects\String\Token;
use AmeliaBooking\Infrastructure\Common\Container;
use AmeliaBooking\Infrastructure\Common\Exceptions\NotFoundException;
use AmeliaBooking\Infrastructure\Common\Exceptions\QueryExecutionException;
use AmeliaBooking\Infrastructure\Repository\Bookable\Service\CategoryRepository;
use AmeliaBooking\Infrastructure\Repository\Booking\Appointment\CustomerBookingExtraRepository;
use AmeliaBooking\Infrastructure\Repository\Booking\Appointment\CustomerBookingRepository;
use AmeliaBooking\Infrastructure\Repository\Location\LocationRepository;
use AmeliaBooking\Infrastructure\Repository\Payment\PaymentRepository;
use AmeliaBooking\Infrastructure\Repository\Review\ReviewRepository;
use AmeliaBooking\Infrastructure\Repository\User\ProviderRepository;
use AmeliaBooking\Infrastructure\Repository\User\UserRepository;
use Slim\Exception\ContainerValueNotFoundException;

/**
 * Class BookingApplicationService
 *
 * @package AmeliaBooking\Application\Services\Booking
 */
class BookingApplicationService
{
    private $container;

    /**
     * AppointmentApplicationService constructor.
     *
     * @param Container $container
     *
     * @throws \InvalidArgumentException
     */
    public function __construct(Container $container)
    {
        $this->container = $container;
    }

    /**
     * @param CustomerBooking $booking
     *
     * @return boolean
     *
     * @throws QueryExecutionException
     * @throws InvalidArgumentException
     */
    public function delete($booking): bool
    {
        // a booking that was never persisted has nothing to delete - rollbacks hand this method whatever
        // a failed save left behind, so an id-less booking has to be a no-op rather than a dereference
        if (!$booking || !$booking->getId() || !$booking->getId()->getValue()) {
            return true;
        }

        /** @var CustomerBookingRepository $bookingRepository */
        $bookingRepository = $this->container->get('domain.booking.customerBooking.repository');

        /** @var CustomerBookingExtraRepository $customerBookingExtraRepository */
        $customerBookingExtraRepository = $this->container->get('domain.booking.customerBookingExtra.repository');

        /** @var PaymentRepository $paymentRepository */
        $paymentRepository = $this->container->get('domain.payment.repository');

        /** @var PaymentApplicationService $paymentAS */
        $paymentAS = $this->container->get('application.payment.service');

        /** @var Collection $payments */
        $payments = $paymentRepository->getByEntityId($booking->getId()->getValue(), 'customerBookingId');

        /** @var Payment $payment */
        foreach ($payments->getItems() as $payment) {
            if (!$paymentAS->delete($payment)) {
                return false;
            }
        }

        /** @var ReviewRepository $reviewRepository */
        $reviewRepository = $this->container->get('domain.review.repository');

        // the reviews table has no foreign key on customerBookingId, so a review - or an unused review
        // token that was already emailed to the customer - would outlive the booking and leave the
        // public review form pointing at nothing
        if (!$reviewRepository->deleteByCustomerBookingId($booking->getId()->getValue())) {
            return false;
        }

        if (
            !$customerBookingExtraRepository->deleteByEntityId($booking->getId()->getValue(), 'customerBookingId') ||
            !$bookingRepository->delete($booking->getId()->getValue())
        ) {
            return false;
        }

        return true;
    }

    /**
     * @param array $appointment
     * @param array $oldAppointment
     *
     * @return array
     */
    public function getBookingsWithChangedStatus(&$appointment, $oldAppointment)
    {
        $bookings = [];

        foreach ((array)$appointment['bookings'] as $key => $booking) {
            $oldBookingKey = array_search($booking['id'], array_column($oldAppointment['bookings'], 'id'), true);

            $changedStatus = $booking['status'] !== $oldAppointment['bookings'][$oldBookingKey]['status'];

            $oldCanceledOrRejected = $this->isBookingCanceledOrRejectedOrNoShow(
                $oldAppointment['bookings'][$oldBookingKey]['status']
            );

            $newCanceledOrRejected = $this->isBookingCanceledOrRejectedOrNoShow(
                $appointment['bookings'][$key]['status']
            );

            if (empty($appointment['bookings'][$key]['isChangedStatus'])) {
                $appointment['bookings'][$key]['isChangedStatus'] = false;
            }

            $booking['isNew'] = $oldBookingKey === false;

            if ($oldBookingKey === false || ($changedStatus && !($oldCanceledOrRejected && $newCanceledOrRejected))) {
                $appointment['bookings'][$key]['isChangedStatus'] = true;
                $booking['isChangedStatus'] = true;
                $bookings[] = $booking;
            }
        }

        foreach ((array)$oldAppointment['bookings'] as $oldBooking) {
            $newBookingKey = array_search($oldBooking['id'], array_column($appointment['bookings'], 'id'), true);

            if (($newBookingKey === false) && $this->isBookingApprovedOrPending($oldBooking['status'])) {
                $oldBooking['status'] = BookingStatus::REJECTED;

                $oldBooking['isChangedStatus'] = true;

                $bookings[] = $oldBooking;
            }
        }

        return $bookings;
    }

    /**
     * @param string $bookingStatus
     *
     * @return boolean
     */
    public function isBookingApprovedOrPending($bookingStatus)
    {
        return $bookingStatus === BookingStatus::APPROVED || $bookingStatus === BookingStatus::PENDING;
    }

    /**
     * @param string $bookingStatus
     *
     * @return boolean
     */
    public function isBookingCanceledOrRejectedOrNoShow($bookingStatus)
    {
        return $bookingStatus === BookingStatus::CANCELED || $bookingStatus === BookingStatus::REJECTED || $bookingStatus === BookingStatus::NO_SHOW;
    }

    /**
     * @param string $newBookingStatus
     * @param string $oldBookingStatus
     * @param string $newAppointmentStatus
     * @param string $oldAppointmentStatus
     *
     * @return boolean
     */
    public function isAppointmentStatusChangedForBooking($newBookingStatus, $oldBookingStatus, $newAppointmentStatus, $oldAppointmentStatus)
    {
        return (
                // booking has changed status from approved to pending IN already approved appointment
                $oldBookingStatus === BookingStatus::APPROVED &&
                $newBookingStatus === BookingStatus::PENDING &&
                $oldAppointmentStatus === BookingStatus::APPROVED &&
                $newAppointmentStatus === BookingStatus::APPROVED
            ) || (
                // booking has changed status from pending to approved IN already approved appointment
                $oldBookingStatus === BookingStatus::PENDING &&
                $newBookingStatus === BookingStatus::APPROVED &&
                $oldAppointmentStatus === BookingStatus::APPROVED &&
                $newAppointmentStatus === BookingStatus::APPROVED
            ) || (
                // booking has changed status from pending to approved and appointment has changed status from pending to approved
                $oldBookingStatus === BookingStatus::PENDING &&
                $newBookingStatus === BookingStatus::APPROVED &&
                $oldAppointmentStatus === BookingStatus::PENDING &&
                $newAppointmentStatus === BookingStatus::APPROVED
            ) || (
                // booking has changed status from approved to pending and appointment has changed status from approved to pending
                $oldBookingStatus === BookingStatus::APPROVED &&
                $newBookingStatus === BookingStatus::PENDING &&
                $oldAppointmentStatus === BookingStatus::APPROVED &&
                $newAppointmentStatus === BookingStatus::PENDING
            ) || (
                // booking is approved and appointment has changed status (capacity is changed)
                $oldBookingStatus === BookingStatus::APPROVED &&
                $newBookingStatus === BookingStatus::APPROVED &&
                $oldAppointmentStatus === BookingStatus::APPROVED &&
                $newAppointmentStatus === BookingStatus::PENDING
            ) || (
                // booking is approved and appointment has changed status (capacity is changed)
                $oldBookingStatus === BookingStatus::APPROVED &&
                $newBookingStatus === BookingStatus::APPROVED &&
                $oldAppointmentStatus === BookingStatus::PENDING &&
                $newAppointmentStatus === BookingStatus::APPROVED
            );
    }

    /**
     * @param $bookingsArray
     *
     * @return array
     */
    public function filterApprovedBookings($bookingsArray)
    {
        return array_intersect_key(
            $bookingsArray,
            array_flip(array_keys(array_column($bookingsArray, 'status'), 'approved'))
        );
    }

    /**
     * @param array $bookingsArray
     * @param array $statuses
     *
     * @return mixed
     */
    public function removeBookingsByStatuses($bookingsArray, $statuses)
    {
        foreach ($statuses as $status) {
            foreach ($bookingsArray as $bookingKey => $bookingArray) {
                if ($bookingArray['status'] === $status) {
                    unset($bookingsArray[$bookingKey]);
                }
            }
        }

        return $bookingsArray;
    }

    /**
     * Whether the current request comes from an authenticated Amelia admin/manager or a valid API key.
     *
     * @param bool $isValidApiCall
     *
     * @return bool
     */
    public function isBackendAdminOrManager(bool $isValidApiCall = false): bool
    {
        if ($isValidApiCall) {
            return true;
        }

        if ($this->container->has('logged.in.user')) {
            $loggedInUser = $this->container->get('logged.in.user');

            if (
                $loggedInUser instanceof AbstractUser &&
                in_array(
                    $loggedInUser->getType(),
                    [AbstractUser::USER_ROLE_ADMIN, AbstractUser::USER_ROLE_MANAGER],
                    true
                )
            ) {
                return true;
            }
        }

        if (
            !empty($_SERVER['HTTP_AMELIA']) &&
            is_string($_SERVER['HTTP_AMELIA']) &&
            $this->container->has('domain.settings.service') &&
            $this->container->has('domain.api.service')
        ) {
            /** @var SettingsService $settingsService */
            $settingsService = $this->container->get('domain.settings.service');

            /** @var BasicApiService $apiService */
            $apiService = $this->container->get('domain.api.service');

            if (
                $settingsService->isFeatureEnabled('apis') &&
                $apiService->checkApiKeys($_SERVER['HTTP_AMELIA'], $settingsService->getSetting('apiKeys', 'apiKeys'))
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Resolves the authenticated Amelia user from either the WordPress session or a cabinet token/header.
     *
     * @return AbstractUser|null
     */
    private function resolveAuthenticatedBookingUser(): ?AbstractUser
    {
        if ($this->container->has('logged.in.user')) {
            $loggedInUser = $this->container->get('logged.in.user');

            if ($loggedInUser instanceof AbstractUser) {
                return $loggedInUser;
            }
        }

        if (
            !$this->container->has('application.user.service') ||
            !$this->container->has('domain.settings.service')
        ) {
            return null;
        }

        /** @var SettingsService $settingsService */
        $settingsService = $this->container->get('domain.settings.service');

        $authHeader = '';
        if (!empty($_SERVER['HTTP_AUTHORIZATION']) && is_string($_SERVER['HTTP_AUTHORIZATION'])) {
            $authHeader = $_SERVER['HTTP_AUTHORIZATION'];
        } elseif (!empty($_SERVER['REDIRECT_HTTP_AUTHORIZATION']) && is_string($_SERVER['REDIRECT_HTTP_AUTHORIZATION'])) {
            $authHeader = $_SERVER['REDIRECT_HTTP_AUTHORIZATION'];
        }

        $token = Command::getCabinetToken($authHeader, $_COOKIE, $settingsService);

        if ($token === null) {
            return null;
        }

        /** @var UserApplicationService $userAS */
        $userAS = $this->container->get('application.user.service');

        foreach ([Entities::CUSTOMER, Entities::PROVIDER] as $cabinetType) {
            try {
                return $userAS->authorization($token, $cabinetType);
            } catch (\Exception $e) {
            }
        }

        return null;
    }

    /**
     * Whether the current caller may attach to or enrich an existing customer profile by customer ID/match.
     *
     * @param int|null $targetCustomerId
     * @param string   $requestType
     *
     * @return bool
     */
    public function canUseExistingCustomerData(?int $targetCustomerId = null, string $requestType = Entities::APPOINTMENT): bool
    {
        if ($this->isBackendAdminOrManager()) {
            return true;
        }

        $authUser = $this->resolveAuthenticatedBookingUser();

        if (!$authUser) {
            return false;
        }

        if ($authUser->getType() === AbstractUser::USER_ROLE_PROVIDER) {
            if (!$this->container->has('domain.settings.service')) {
                return false;
            }

            /** @var SettingsService $settingsService */
            $settingsService = $this->container->get('domain.settings.service');

            return $requestType === Entities::EVENT
                ? (bool)$settingsService->getSetting('roles', 'allowWriteEvents')
                : (bool)$settingsService->getSetting('roles', 'allowWriteAppointments');
        }

        if ($authUser->getType() === AbstractUser::USER_ROLE_CUSTOMER) {
            /** @var Id|null $authUserId */
            $authUserId = $authUser->getId();

            return $targetCustomerId !== null &&
                $authUserId !== null &&
                $authUserId->getValue() === $targetCustomerId;
        }

        return false;
    }

    /**
     * Whether the current caller may populate a missing email address onto an existing customer profile.
     *
     * @param int|null $targetCustomerId
     * @param string   $requestType
     *
     * @return bool
     */
    public function canBackfillExistingCustomerEmail(?int $targetCustomerId = null, string $requestType = Entities::APPOINTMENT): bool
    {
        if (!$this->canUseExistingCustomerData($targetCustomerId, $requestType)) {
            return false;
        }

        if ($this->isBackendAdminOrManager()) {
            return true;
        }

        $authUser = $this->resolveAuthenticatedBookingUser();

        if ($authUser && $authUser->getType() === AbstractUser::USER_ROLE_PROVIDER) {
            if (!$this->container->has('domain.settings.service')) {
                return false;
            }

            /** @var SettingsService $settingsService */
            $settingsService = $this->container->get('domain.settings.service');

            return (bool)$settingsService->getSetting('roles', 'allowWriteCustomers');
        }

        return $authUser !== null;
    }

    /**
     * @param array $data
     *
     * @return array
     * @throws \Exception
     */
    public function getAppointmentData($data): array
    {
        /** @var SettingsService $settingsService */
        $settingsService = $this->container->get('domain.settings.service');

        $isBackendAdminOrManager = $this->isBackendAdminOrManager();
        $requestType = !empty($data['type']) ? $data['type'] : Entities::APPOINTMENT;

        if (!empty($data['packageBookingFromBackend']) && $isBackendAdminOrManager) {
            $data['packageBookingFromBackend'] = true;
        } else {
            unset($data['packageBookingFromBackend']);
        }

        if (!empty($data['isBackendOrCabinet']) && $this->canUseExistingCustomerData(null, $requestType)) {
            $data['isBackendOrCabinet'] = true;
        } else {
            unset($data['isBackendOrCabinet']);
        }

        if (isset($data['isCart'])) {
            $data['isCart'] = is_string($data['isCart'])
                ? filter_var($data['isCart'], FILTER_VALIDATE_BOOLEAN)
                : !empty($data['isCart']);
        }

        if (isset($data['utcOffset']) && $data['utcOffset'] === '') {
            $data['utcOffset'] = null;
        }

        if (empty($data['recurring'])) {
            $data['recurring'] = [];
        }

        if (empty($data['package'])) {
            $data['package'] = [];
        }

        if (isset($data['bookings'][0]['customFields']) && !$data['bookings'][0]['customFields']) {
            $data['bookings'][0]['customFields'] = null;
        }

        if (isset($data['bookings'][0]['utcOffset']) && $data['bookings'][0]['utcOffset'] === '') {
            $data['bookings'][0]['utcOffset'] = null;
        }

        if (isset($data['bookings'][0]['duration']) && $data['bookings'][0]['duration'] === '') {
            $data['bookings'][0]['duration'] = null;
        }

        if (isset($data['timeZone']) && $data['timeZone'] === '') {
            $data['timeZone'] = null;
        }

        if (isset($data['utc']) && $data['utc'] === '') {
            $data['utc'] = null;
        }

        if (isset($data['bookings'][0]) && !isset($data['bookings'][0]['customerId'])) {
            $data['bookings'][0]['customerId'] = null;
        }

        if (isset($data['bookings'][0]['customer']) && !isset($data['bookings'][0]['customer']['id'])) {
            $data['bookings'][0]['customer']['id'] = null;
        }

        if (isset($data['bookings'][0]['customer']) && array_key_exists('type', $data['bookings'][0]['customer'])) {
            $data['bookings'][0]['customer']['type'] = AbstractUser::USER_ROLE_CUSTOMER;
        }

        if (isset($data['bookings'][0]['customer']) && array_key_exists('externalId', $data['bookings'][0]['customer'])) {
            $data['bookings'][0]['customer']['externalId'] = null;
        }

        if (!empty($data['bookings'][0]['customer']['firstName'])) {
            $data['bookings'][0]['customer']['firstName'] =
                sanitize_text_field($data['bookings'][0]['customer']['firstName']);
        }

        if (!empty($data['bookings'][0]['customer']['lastName'])) {
            $data['bookings'][0]['customer']['lastName'] =
                sanitize_text_field($data['bookings'][0]['customer']['lastName']);
        }

        if (!empty($data['bookings'][0]['customer']['email'])) {
            $data['bookings'][0]['customer']['email'] =
                sanitize_email($data['bookings'][0]['customer']['email']);
        }

        if (!empty($data['bookings'][0]['customer']['phone'])) {
            $data['bookings'][0]['customer']['phone'] =
                sanitize_text_field($data['bookings'][0]['customer']['phone']);
        }

        if (!empty($data['bookings'][0]['customer']['countryPhoneIso'])) {
            $data['bookings'][0]['customer']['countryPhoneIso'] =
                sanitize_text_field($data['bookings'][0]['customer']['countryPhoneIso']);
        }

        if (!empty($data['bookings'][0]['customer']['pictureThumbPath'])) {
            $data['bookings'][0]['customer']['pictureThumbPath'] =
                sanitize_url($data['bookings'][0]['customer']['pictureThumbPath']);
        }

        if (!empty($data['bookings'][0]['customer']['pictureFullPath'])) {
            $data['bookings'][0]['customer']['pictureFullPath'] =
                sanitize_url($data['bookings'][0]['customer']['pictureFullPath']);
        }

        if (!empty($data['bookings'][0]['customer']['note'])) {
            $data['bookings'][0]['customer']['note'] =
                sanitize_text_field($data['bookings'][0]['customer']['note']);
        }

        if (!empty($data['bookings'][0]['customFields'])) {
            $customFields = $data['bookings'][0]['customFields'];

            foreach ($customFields as $customFieldId => $customField) {
                if (isset($customField['label'])) {
                    $customFields[$customFieldId]['label'] = is_scalar($customField['label'])
                        ? sanitize_text_field($customField['label']) : '';
                }

                foreach ($customField as $key => $value) {
                    if (!in_array($key, ['type', 'value', 'label'])) {
                        unset($customFields[$customFieldId][$key]);
                    }
                }

                if (
                    in_array(
                        $customField['type'],
                        ['text-area', 'file', 'text', 'select', 'checkbox', 'radio', 'datepicker', 'address']
                    )
                ) {
                    if ($customField['type'] === 'file') {
                        if (!empty($customField['value'])) {
                            foreach ($customFields[$customFieldId]['value'] as $index => $value) {
                                $customFields[$customFieldId]['value'][$index] = [
                                    'name' => sanitize_text_field($value['name'])
                                ];
                            }
                        }
                    } elseif ($customField['type'] === 'checkbox') {
                        if (isset($customField['value'])) {
                            foreach ($customFields[$customFieldId]['value'] as $index => $value) {
                                $customFields[$customFieldId]['value'][$index] = sanitize_text_field($value);
                            }
                        }
                    } else {
                        $customFields[$customFieldId]['value'] =
                            sanitize_text_field($customFields[$customFieldId]['value']);
                    }
                } else {
                    unset($customFields[$customFieldId]);
                }
            }

            $data['bookings'][0]['customFields'] = $customFields;
        }

        if (isset($data['bookings'][0]['customer']['id']) && $data['bookings'][0]['customer']['id'] === '') {
            $data['bookings'][0]['customer']['id'] = null;
        }

        if (isset($data['bookings'][0]['customer']['phone']) && $data['bookings'][0]['customer']['phone'] === '') {
            $data['bookings'][0]['customer']['phone'] = null;
        }

        if (isset($data['bookings'][0]['customerId']) && $data['bookings'][0]['customerId'] === '') {
            $data['bookings'][0]['customerId'] = null;
        }

        if (isset($data['bookings'][0]['couponCode']) && $data['bookings'][0]['couponCode'] === '') {
            $data['bookings'][0]['couponCode'] = null;
        }

        // Discount is applied only after couponCode is resolved on the server.
        // Booking/extra IDs cannot be supplied when creating a new booking.
        if (!empty($data['bookings']) && is_array($data['bookings'])) {
            foreach ($data['bookings'] as $index => $booking) {
                if (!is_array($booking)) {
                    continue;
                }

                unset(
                    $data['bookings'][$index]['id'],
                    $data['bookings'][$index]['coupon'],
                    $data['bookings'][$index]['couponId']
                );

                $requestedCustomerId =
                    isset($data['bookings'][$index]['customerId']) &&
                    $data['bookings'][$index]['customerId'] !== ''
                        ? (int)$data['bookings'][$index]['customerId']
                        : null;

                if (
                    $requestedCustomerId !== null &&
                    !$this->canUseExistingCustomerData($requestedCustomerId, $requestType)
                ) {
                    $data['bookings'][$index]['customerId'] = null;
                }

                if (
                    isset($data['bookings'][$index]['customer']) &&
                    is_array($data['bookings'][$index]['customer'])
                ) {
                    $requestedNestedId =
                        isset($data['bookings'][$index]['customer']['id']) &&
                        $data['bookings'][$index]['customer']['id'] !== ''
                            ? (int)$data['bookings'][$index]['customer']['id']
                            : null;

                    if (
                        $requestedNestedId !== null &&
                        !$this->canUseExistingCustomerData($requestedNestedId, $requestType)
                    ) {
                        $data['bookings'][$index]['customer']['id'] = null;
                    }
                }

                if (
                    !$isBackendAdminOrManager &&
                    $requestType !== Entities::EVENT &&
                    isset($data['bookings'][$index]['status']) &&
                    $data['bookings'][$index]['status'] !== BookingStatus::WAITING
                ) {
                    unset($data['bookings'][$index]['status']);
                }

                if (!empty($data['bookings'][$index]['extras']) && is_array($data['bookings'][$index]['extras'])) {
                    foreach ($data['bookings'][$index]['extras'] as $extraIndex => $extra) {
                        if (!is_array($extra)) {
                            continue;
                        }

                        unset(
                            $data['bookings'][$index]['extras'][$extraIndex]['id'],
                            $data['bookings'][$index]['extras'][$extraIndex]['customerBookingId']
                        );
                    }
                }
            }
        }

        if (isset($data['locationId']) && $data['locationId'] === '') {
            $data['locationId'] = null;
        }

        if (isset($data['recaptcha']) && $data['recaptcha'] === '') {
            $data['recaptcha'] = null;
        }

        if (isset($data['recurring']) && is_array($data['recurring'])) {
            foreach ($data['recurring'] as $key => $recurringData) {
                if (!is_array($recurringData)) {
                    continue;
                }

                unset($data['recurring'][$key]['id']);

                if (!empty($data['recurring'][$key]['extras']) && is_array($data['recurring'][$key]['extras'])) {
                    foreach ($data['recurring'][$key]['extras'] as $extraIndex => $extra) {
                        if (!is_array($extra)) {
                            continue;
                        }

                        unset(
                            $data['recurring'][$key]['extras'][$extraIndex]['id'],
                            $data['recurring'][$key]['extras'][$extraIndex]['customerBookingId']
                        );
                    }
                }

                if (!empty($data['recurring'][$key]['bookings']) && is_array($data['recurring'][$key]['bookings'])) {
                    foreach ($data['recurring'][$key]['bookings'] as $bookingIndex => $recurringBooking) {
                        if (!is_array($recurringBooking)) {
                            continue;
                        }

                        unset(
                            $data['recurring'][$key]['bookings'][$bookingIndex]['id'],
                            $data['recurring'][$key]['bookings'][$bookingIndex]['coupon'],
                            $data['recurring'][$key]['bookings'][$bookingIndex]['couponId']
                        );

                        if (
                            !empty($data['recurring'][$key]['bookings'][$bookingIndex]['extras']) &&
                            is_array($data['recurring'][$key]['bookings'][$bookingIndex]['extras'])
                        ) {
                            foreach (
                                $data['recurring'][$key]['bookings'][$bookingIndex]['extras'] as $extraIndex => $extra
                            ) {
                                if (!is_array($extra)) {
                                    continue;
                                }

                                unset(
                                    $data['recurring'][$key]['bookings'][$bookingIndex]['extras'][$extraIndex]['id'],
                                    $data['recurring'][$key]['bookings'][$bookingIndex]['extras'][$extraIndex]['customerBookingId']
                                );
                            }
                        }
                    }
                }

                if (
                    isset($data['recurring'][$key]['locationId']) &&
                    $data['recurring'][$key]['locationId'] === ''
                ) {
                    $data['recurring'][$key]['locationId'] = null;
                }
            }
        }

        if (isset($data['package'])) {
            foreach ($data['package'] as $key => $recurringData) {
                if (
                    isset($data['package'][$key]['locationId']) &&
                    $data['package'][$key]['locationId'] === ''
                ) {
                    $data['package'][$key]['locationId'] = null;
                }

                if (isset($data['package'][$key]['utcOffset']) && $data['package'][$key]['utcOffset'] === '') {
                    $data['package'][$key]['utcOffset'] = null;
                }
            }
        }

        // Convert UTC slot to slot in TimeZone based on Settings
        if (
            (isset($data['bookingStart']) &&
            isset($data['bookings'][0]['utcOffset']) &&
            $settingsService->getSetting('general', 'showClientTimeZone')) ||
            (isset($data['utc']) ? (isset($data['bookingStart']) && $data['utc'] === true) : false)
        ) {
            $data['bookingStart'] = DateTimeService::getCustomDateTimeFromUtc(
                $data['bookingStart']
            );

            if (isset($data['recurring'])) {
                foreach ($data['recurring'] as $key => $recurringData) {
                    $data['recurring'][$key]['bookingStart'] = DateTimeService::getCustomDateTimeFromUtc(
                        $recurringData['bookingStart']
                    );
                }
            }
        } elseif (isset($data['utc']) && $data['utc'] === false && !empty($data['timeZone'])) {
            $data['bookingStart'] = DateTimeService::getDateTimeObjectInTimeZone(
                $data['bookingStart'],
                $data['timeZone']
            )->setTimezone(DateTimeService::getTimeZone())->format('Y-m-d H:i:s');
        }

        if (
            $settingsService->getSetting('general', 'showClientTimeZone') &&
            !empty($data['package'])
        ) {
            foreach ($data['package'] as $key => $recurringData) {
                $data['package'][$key]['bookingStart'] = DateTimeService::getCustomDateTimeFromUtc(
                    $recurringData['bookingStart']
                );
            }
        }

        return $data;
    }

    /**
     * @param array $data
     *
     * @return Appointment|Event
     *
     * @throws QueryExecutionException
     * @throws NotFoundException
     * @throws ContainerValueNotFoundException
     * @throws InvalidArgumentException
     */
    public function getReservationEntity($data)
    {
        /** @var Appointment|Event|null $reservation */
        $reservation = null;

        switch ($data['type']) {
            case Entities::APPOINTMENT:
                $reservation = AppointmentFactory::create($data);

                break;

            case Entities::EVENT:
                $reservation = EventFactory::create($data);

                break;
            case Entities::PACKAGE:
                $reservation = PackageFactory::create($data);

                break;
        }

        /** @var UserRepository $userRepository */
        $userRepository = $this->container->get('domain.users.repository');

        /** @var ProviderRepository $providerRepository */
        $providerRepository = $this->container->get('domain.users.providers.repository');

        /** @var LocationRepository $locationRepository */
        $locationRepository = $this->container->get('domain.locations.repository');

        /** @var CustomerBookingRepository $bookingRepository */
        $bookingRepository = $this->container->get('domain.booking.customerBooking.repository');

        /** @var Collection $indexedBookings */
        $indexedBookings = new Collection();

        /** @var CustomerBooking $booking */
        foreach ($reservation->getBookings()->getItems() as $booking) {
            if ($booking->getCustomer() === null && $booking->getCustomerId() !== null) {
                /** @var Customer $customer */
                $customer = $userRepository->getById($booking->getCustomerId()->getValue());

                $booking->setCustomer(UserFactory::create(array_merge($customer->toArray(), ['type' => 'customer'])));
            }

            $token = $bookingRepository->getToken($booking->getId()->getValue());

            if (!empty($token['token'])) {
                $booking->setToken(new Token($token['token']));
            }

            $indexedBookings->addItem($booking, $booking->getId()->getValue());
        }

        $reservation->setBookings($indexedBookings);

        $locationId = $reservation->getLocation() === null && $reservation->getLocationId() !== null ?
            $reservation->getLocationId()->getValue() : null;

        switch ($reservation->getType()->getValue()) {
            case Entities::APPOINTMENT:
                if ($reservation->getService() === null && $reservation->getServiceId() !== null) {
                    /** @var BookableApplicationService $bookableAS */
                    $bookableAS = $this->container->get('application.bookable.service');

                    /** @var Service $service */
                    $service = $bookableAS->getAppointmentService(
                        $reservation->getServiceId()->getValue(),
                        $reservation->getProviderId()->getValue()
                    );

                    $reservation->setService($service);
                }

                if (
                    $reservation->getService() !== null &&
                    $reservation->getService()->getCategory() === null &&
                    $reservation->getService()->getCategoryId() !== null
                ) {
                    /** @var CategoryRepository $categoryRepository */
                    $categoryRepository = $this->container->get('domain.bookable.category.repository');

                    $category = $categoryRepository->getById($reservation->getService()->getCategoryId()->getValue());

                    $reservation->getService()->setCategory($category);
                }

                if ($reservation->getProvider() === null && $reservation->getProviderId() !== null) {
                    /** @var Provider $provider */
                    $provider = $providerRepository->getWithSchedule(
                        ['providers' => [$reservation->getProviderId()->getValue()]]
                    )->getItem($reservation->getProviderId()->getValue());

                    $reservation->setProvider($provider);
                }

                if (
                    $reservation->getLocation() === null &&
                    $reservation->getLocationId() === null &&
                    $reservation->getProvider() !== null &&
                    $reservation->getProvider()->getLocationId() !== null
                ) {
                    $locationId = $reservation->getProvider()->getLocationId()->getValue();
                }

                break;
        }

        if ($locationId !== null) {
            /** @var Location $location */
            $location = $locationRepository->getById($locationId);

            $reservation->setLocation($location);
        }

        return $reservation;
    }

    /**
     * @param array $data
     *
     * @return CustomerBooking
     *
     * @throws QueryExecutionException
     * @throws NotFoundException
     * @throws ContainerValueNotFoundException
     * @throws InvalidArgumentException
     */
    public function getBookingEntity($data)
    {
        /** @var CustomerBooking $booking */
        $booking = CustomerBookingFactory::create($data);

        /** @var UserRepository $userRepository */
        $userRepository = $this->container->get('domain.users.repository');

        /** @var CustomerBookingRepository $bookingRepository */
        $bookingRepository = $this->container->get('domain.booking.customerBooking.repository');

        if ($booking->getCustomerId() !== null) {
            /** @var Customer $customer */
            $customer = $userRepository->getById($booking->getCustomerId()->getValue());

            $booking->setCustomer(UserFactory::create(array_merge($customer->toArray(), ['type' => 'customer'])));
        }

        $token = $bookingRepository->getToken($booking->getId()->getValue());

        if (!empty($token['token'])) {
            $booking->setToken(new Token($token['token']));
        }

        return $booking;
    }

    /**
     * @param Appointment|Event $reservation
     *
     * @return void
     *
     * @throws InvalidArgumentException
     * @throws NotFoundException
     * @throws QueryExecutionException
     */
    public function setReservationEntities($reservation)
    {
        /** @var UserRepository $userRepository */
        $userRepository = $this->container->get('domain.users.repository');

        /** @var ProviderRepository $providerRepository */
        $providerRepository = $this->container->get('domain.users.providers.repository');

        /** @var LocationRepository $locationRepository */
        $locationRepository = $this->container->get('domain.locations.repository');

        /** @var CategoryRepository $categoryRepository */
        $categoryRepository = $this->container->get('domain.bookable.category.repository');

        /** @var CustomerBooking $booking */
        foreach ($reservation->getBookings()->getItems() as $booking) {
            if ($booking->getCustomer() === null && $booking->getCustomerId() !== null) {
                /** @var Customer $customer */
                $customer = $userRepository->getById($booking->getCustomerId()->getValue());

                $booking->setCustomer(UserFactory::create(array_merge($customer->toArray(), ['type' => 'customer'])));
            }
        }

        $locationId = $reservation->getLocation() === null && $reservation->getLocationId() !== null ?
            $reservation->getLocationId()->getValue() : null;

        if ($reservation->getType()->getValue() == Entities::APPOINTMENT) {
            if ($reservation->getService() === null && $reservation->getServiceId() !== null) {
                /** @var BookableApplicationService $bookableAS */
                $bookableAS = $this->container->get('application.bookable.service');

                /** @var Service $service */
                $service = $bookableAS->getAppointmentService(
                    $reservation->getServiceId()->getValue(),
                    $reservation->getProviderId()->getValue()
                );

                if ($service->getCategory() === null && $service->getCategoryId() !== null) {
                    /** @var Category $category */
                    $category = $categoryRepository->getById($service->getCategoryId()->getValue());

                    $service->setCategory($category);
                }

                $reservation->setService($service);
            }

            if ($reservation->getProvider() === null && $reservation->getProviderId() !== null) {
                /** @var Collection $providers */
                $providers = $providerRepository->getWithSchedule(
                    ['providers' => [$reservation->getProviderId()->getValue()]]
                );

                /** @var Provider $provider */
                $provider = count($providers->getItems()) ? $providers->getItem($reservation->getProviderId()->getValue()) : null;

                if ($provider) {
                    $reservation->setProvider($provider);
                }
            }

            if (
                $reservation->getLocation() === null &&
                $reservation->getLocationId() === null &&
                $reservation->getProvider() !== null &&
                $reservation->getProvider()->getLocationId() !== null
            ) {
                $locationId = $reservation->getProvider()->getLocationId()->getValue();
            }
        }

        if ($locationId !== null) {
            /** @var Location $location */
            $location = $locationRepository->getById($locationId);

            $reservation->setLocation($location);
        }
    }

    /**
     * @param Collection $bookings
     *
     * @return boolean
     */
    public function isBookingAdded($bookings)
    {
        foreach ($bookings->getItems() as $booking) {
            if (!$booking->getId() || $booking->getId()->getValue() === 0) {
                return true;
            }
        }
        return false;
    }

    /**
     * Set already filled entities from other appointments (service, provider, location, customers) to target appointment
     *
     * @param Appointment $appointment
     * @param Collection  $filledAppointments
     *
     * @return void
     * @throws InvalidArgumentException
     */
    private function setFilledAppointmentEntities($appointment, $filledAppointments)
    {
        /** @var Collection $customers */
        $customers = new Collection();

        /** @var Appointment $filledAppointment */
        foreach ($filledAppointments->getItems() as $filledAppointment) {
            if (
                $appointment->getProviderId() &&
                !$appointment->getProvider() &&
                $filledAppointment->getProvider() &&
                $filledAppointment->getProvider()->getId()->getValue() === $appointment->getProviderId()->getValue()
            ) {
                $appointment->setProvider($filledAppointment->getProvider());
            }

            if (
                $appointment->getLocationId() &&
                !$appointment->getLocation() &&
                $filledAppointment->getLocation() &&
                $filledAppointment->getLocation()->getId()->getValue() === $appointment->getLocationId()->getValue()
            ) {
                $appointment->setLocation($filledAppointment->getLocation());
            }

            if (
                $appointment->getServiceId() &&
                $appointment->getProviderId() &&
                !$appointment->getService() &&
                $filledAppointment->getService() &&
                $filledAppointment->getService()->getId()->getValue() === $appointment->getServiceId()->getValue() &&
                $filledAppointment->getProvider() &&
                $filledAppointment->getProvider()->getId()->getValue() === $appointment->getProviderId()->getValue()
            ) {
                $appointment->setService($filledAppointment->getService());
            }

            /** @var CustomerBooking $booking */
            foreach ($filledAppointment->getBookings()->getItems() as $booking) {
                if ($booking->getCustomer() && !$customers->keyExists($booking->getCustomer()->getId()->getValue())) {
                    $customers->addItem($booking->getCustomer(), $booking->getCustomer()->getId()->getValue());
                }
            }
        }

        /** @var CustomerBooking $booking */
        foreach ($appointment->getBookings()->getItems() as $booking) {
            if (
                !$booking->getCustomer() &&
                $booking->getCustomerId() &&
                $customers->keyExists($booking->getCustomerId()->getValue())
            ) {
                $booking->setCustomer($customers->getItem($booking->getCustomerId()->getValue()));
            }
        }
    }

    /**
     * Set entities (service, provider, location, customers) to targetAppointment
     *
     * @param Appointment     $appointment
     * @param Collection|null $filledAppointments
     *
     * @return void
     *
     * @throws InvalidArgumentException
     * @throws NotFoundException
     * @throws QueryExecutionException
     */
    public function setAppointmentEntities($appointment, $filledAppointments = null)
    {
        if ($filledAppointments && $filledAppointments->length()) {
            $this->setFilledAppointmentEntities($appointment, $filledAppointments);
        }

        /** @var CustomerBooking $booking */
        foreach ($appointment->getBookings()->getItems() as $booking) {
            if ($booking->getCustomer() === null && $booking->getCustomerId() !== null) {
                /** @var UserRepository $userRepository */
                $userRepository = $this->container->get('domain.users.repository');

                /** @var Customer $customer */
                $customer = $userRepository->getById($booking->getCustomerId()->getValue());

                $booking->setCustomer(UserFactory::create(array_merge($customer->toArray(), ['type' => 'customer'])));
            }
        }

        if ($appointment->getService() === null && $appointment->getServiceId() !== null) {
            /** @var BookableApplicationService $bookableAS */
            $bookableAS = $this->container->get('application.bookable.service');

            /** @var Service $service */
            $service = $bookableAS->getAppointmentService(
                $appointment->getServiceId()->getValue(),
                $appointment->getProviderId()->getValue()
            );

            if ($service->getCategory() === null && $service->getCategoryId() !== null) {
                /** @var CategoryRepository $categoryRepository */
                $categoryRepository = $this->container->get('domain.bookable.category.repository');

                /** @var Category $category */
                $category = $categoryRepository->getById($service->getCategoryId()->getValue());

                $service->setCategory($category);
            }

            $appointment->setService($service);
        }

        if ($appointment->getProvider() === null && $appointment->getProviderId() !== null) {
            /** @var ProviderRepository $providerRepository */
            $providerRepository = $this->container->get('domain.users.providers.repository');

            /** @var Provider $provider */
            $provider = $providerRepository->getById($appointment->getProviderId()->getValue());

            $appointment->setProvider($provider);
        }

        $locationId = $appointment->getLocation() === null && $appointment->getLocationId() !== null ?
            $appointment->getLocationId()->getValue() : null;

        if (
            $appointment->getLocation() === null &&
            $appointment->getLocationId() === null &&
            $appointment->getProvider() !== null &&
            $appointment->getProvider()->getLocationId() !== null
        ) {
            $locationId = $appointment->getProvider()->getLocationId()->getValue();
        }

        if ($appointment->getLocation() === null && $locationId !== null) {
            /** @var LocationRepository $locationRepository */
            $locationRepository = $this->container->get('domain.locations.repository');

            /** @var Location $location */
            $location = $locationRepository->getById($locationId);

            $appointment->setLocation($location);
        }
    }

    /**
     * @param int      $entityId
     * @param string   $entityType
     * @param int|null $userId
     * @param string   $userType
     *
     * @return void
     * @throws InvalidArgumentException
     * @throws QueryExecutionException
     */
    public function bookingRescheduled($entityId, $entityType, $userId, $userType): void
    {
        /** @var EmailNotificationService $notificationService */
        $notificationService = $this->container->get('application.emailNotification.service');
        /** @var SMSNotificationService $smsNotificationService */
        $smsNotificationService = $this->container->get('application.smsNotification.service');
        /** @var AbstractWhatsAppNotificationService $whatsAppNotificationService */
        $whatsAppNotificationService = $this->container->get('application.whatsAppNotification.service');
        /** @var SettingsService $settingsService */
        $settingsService = $this->container->get('domain.settings.service');
        /** @var PushNotificationService $pushNotificationService */
        $pushNotificationService = $this->container->get('application.mobile.pushNotification.service');

        $notificationService->invalidateSentScheduledNotifications(
            $entityId,
            $entityType,
            $userId,
            $userType
        );

        if ($settingsService->getSetting('notifications', 'smsSignedIn') === true) {
            $smsNotificationService->invalidateSentScheduledNotifications(
                $entityId,
                $entityType,
                $userId,
                $userType
            );
        }

        if ($whatsAppNotificationService->checkRequiredFields()) {
            $whatsAppNotificationService->invalidateSentScheduledNotifications(
                $entityId,
                $entityType,
                $userId,
                $userType
            );
        }

        if ($entityType === Entities::APPOINTMENT) {
            $pushNotificationService->invalidateScheduledReminders((int) $entityId);
        }
    }
}
