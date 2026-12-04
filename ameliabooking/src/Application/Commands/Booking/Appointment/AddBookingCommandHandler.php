<?php

namespace AmeliaBooking\Application\Commands\Booking\Appointment;

use AmeliaBooking\Application\Commands\CommandHandler;
use AmeliaBooking\Application\Commands\CommandResult;
use AmeliaBooking\Application\Services\Helper\HelperService;
use AmeliaBooking\Application\Services\Reservation\AbstractReservationService;
use AmeliaBooking\Application\Services\User\UserApplicationService;
use AmeliaBooking\Domain\Common\Exceptions\AuthorizationException;
use AmeliaBooking\Domain\Common\Exceptions\InvalidArgumentException;
use AmeliaBooking\Domain\Entity\Booking\Reservation;
use AmeliaBooking\Domain\Entity\Entities;
use AmeliaBooking\Domain\Entity\User\AbstractUser;
use AmeliaBooking\Domain\Services\Settings\SettingsService;
use AmeliaBooking\Domain\ValueObjects\Number\Integer\Id;
use AmeliaBooking\Domain\ValueObjects\String\PaymentType;
use AmeliaBooking\Infrastructure\Common\Exceptions\QueryExecutionException;
use Exception;

/**
 * Class AddBookingCommandHandler
 *
 * @package AmeliaBooking\Application\Commands\Booking\Appointment
 */
class AddBookingCommandHandler extends CommandHandler
{
    /**
     * @var array
     */
    public $mandatoryFields = [
        'bookings',
    ];

    /**
     * @param AddBookingCommand $command
     *
     * @return CommandResult
     * @throws InvalidArgumentException
     * @throws QueryExecutionException
     * @throws Exception
     */
    public function handle(AddBookingCommand $command): CommandResult
    {
        $this->checkMandatoryFields($command);

        // Public /bookings validates, capacity-checks and charges only bookings[0]. Extra elements
        // would still be persisted (with payment rows) on new appointments — reject them here.
        // Multi-customer group booking uses authenticated POST /appointments instead.
        $bookings = $command->getField('bookings');
        if (
            !is_array($bookings) ||
            count($bookings) !== 1 ||
            !array_key_exists(0, $bookings) ||
            !is_array($bookings[0])
        ) {
            $result = new CommandResult();
            $result->setResult(CommandResult::RESULT_ERROR);
            $result->setMessage('Invalid bookings payload');

            return $result;
        }

        $isPackageBooking = $this->isPackageBooking($bookings[0]);

        $appointmentData = $this->getAppointmentData(
            $command->getFields(),
            !$isPackageBooking && !$command->isValidApiCall()
                ? [
                    PaymentType::ON_SITE,
                    PaymentType::PAY_PAL,
                    PaymentType::STRIPE,
                    PaymentType::SQUARE,
                    PaymentType::RAZORPAY,
                ]
                : null
        );

        /** @var AbstractReservationService $reservationService */
        $reservationService = $this->container->get('application.reservation.service')->get(
            $command->getField('type') ?: Entities::APPOINTMENT
        );

        $appointmentData = apply_filters('amelia_before_booking_added_filter', $appointmentData);

        do_action('amelia_before_booking_added', $appointmentData);

        // the filter can attach package data of its own, so the check below follows what is booked
        $isPackageBooking = $this->isPackageBooking($appointmentData['bookings'][0]);

        $validateCoupon = true;

        if (
            $command->getField('validateCoupon') === false &&
            $this->getContainer()->getPermissionsService()->currentUserCanWrite(Entities::COUPONS)
        ) {
            $validateCoupon = false;
        }

        /** @var Reservation $reservation */
        $reservation = $reservationService->getNew($validateCoupon, true, true);

        // booked on the customer's behalf (admin or manager, or an API call), not by the customer
        $isBackendPackageBooking = $isPackageBooking && $command->isValidApiCall();

        // package appointment booking is available only for logged in users (WP dashboard or panel),
        // or for an API call, which is already authenticated by its key
        if ($isPackageBooking && !$command->isValidApiCall()) {
            if ($command->getToken()) {
                /** @var UserApplicationService $userAS */
                $userAS = $this->container->get('application.user.service');

                try {
                    /** @var AbstractUser $user */
                    $user = $userAS->authorization(
                        $command->getToken(),
                        Entities::CUSTOMER
                    );
                } catch (AuthorizationException $e) {
                    $result = new CommandResult();

                    $result->setResult(CommandResult::RESULT_ERROR);
                    $result->setData(
                        [
                            'reauthorize' => true
                        ]
                    );

                    return $result;
                }
            } else {
                /** @var AbstractUser $user */
                $user = $this->container->get('logged.in.user');
            }

            $bookingCustomerId = !empty($appointmentData['bookings'][0]['customer']['id'])
                ? (int)$appointmentData['bookings'][0]['customer']['id']
                : null;

            // user must be admin, manager or customer (same as the customer in the booking)
            if (
                !$user ||
                (
                    $user->getType() !== AbstractUser::USER_ROLE_ADMIN &&
                    $user->getType() !== AbstractUser::USER_ROLE_MANAGER &&
                    $user->getId()->getValue() !== $bookingCustomerId
                )
            ) {
                $result = new CommandResult();

                $result->setResult(CommandResult::RESULT_ERROR);

                return $result;
            }

            $isBackendPackageBooking = in_array(
                $user->getType(),
                [AbstractUser::USER_ROLE_ADMIN, AbstractUser::USER_ROLE_MANAGER],
                true
            );

            $appointmentData['payment'] = null;
        }

        $result = $reservationService->processRequest($appointmentData, $reservation, true);

        // The admin panel books a package appointment through this flow with instant post-booking
        // actions, which send the notifications from the result data, so both values have to be in it
        // by then. The notifications trust them, so only a booking made on the customer's behalf sets them.
        if (
            $isBackendPackageBooking &&
            !empty($appointmentData['packageBookingFromBackend']) &&
            $result->getResult() === CommandResult::RESULT_SUCCESS &&
            is_array($result->getData())
        ) {
            $result->setData(
                array_merge(
                    $result->getData(),
                    [
                        'packageBookingFromBackend' => true,
                        // "Notify the customer(s)" of this request; a booking added to an existing appointment
                        // must not take that appointment's own setting (absent means on, as for the appointment)
                        'notifyCustomer'            => !isset($appointmentData['notifyParticipants']) ||
                            !empty($appointmentData['notifyParticipants']),
                    ]
                )
            );
        }

        /** @var SettingsService $settingsService */
        $settingsService = $this->container->get('domain.settings.service');

        if ($settingsService->getSetting('general', 'runInstantPostBookingActions') || !empty($command->getField('runInstantPostBookingActions'))) {
            $reservationService->runPostBookingActions($result);
        }

        if ($result->getResult() === CommandResult::RESULT_SUCCESS && $reservation) {
            $data = $result->getData();
            $data['wpAmeliaNonce'] = wp_create_nonce('ajax-nonce');

            /** @var HelperService $helperService */
            $helperService = $this->container->get('application.helper.service');

            /** @var AbstractUser $customer */
            $customer = $reservation->getCustomer();

            if ($customer && $customer->getEmail() && $customer->getEmail()->getValue()) {
                /** @var Id|null $customerId */
                $customerId = $customer->getId();

                $data['customerCabinetUrl'] = $helperService->getCustomerCabinetUrl(
                    $customer->getEmail()->getValue(),
                    $reservation->isNewUser()->getValue() ? 'email' : null,
                    null,
                    null,
                    $reservation->getLocale() ? $reservation->getLocale()->getValue() : '',
                    $reservation->isNewUser()->getValue(),
                    $customerId ? $customerId->getValue() : null
                );
            }

            $result->setData($data);

            do_action('amelia_after_booking_added', $result ? $result->getData() : null);
        }

        return $result;
    }

    /**
     * A package service is referenced either directly or through the package purchase it belongs to, and
     * both mean the same thing: the appointment was paid for with the package, so it is booked free of
     * charge and only the customer who bought the package (or an admin or manager) may book it.
     *
     * @param array $booking
     *
     * @return bool
     */
    private function isPackageBooking(array $booking): bool
    {
        return
            !empty($booking['packageCustomerService']['id']) ||
            !empty($booking['packageCustomerService']['packageCustomer']['id']);
    }
}
