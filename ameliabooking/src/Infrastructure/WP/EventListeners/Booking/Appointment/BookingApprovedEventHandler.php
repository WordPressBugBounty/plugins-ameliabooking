<?php

/**
 * @copyright © Melograno Ventures. All rights reserved.
 * @licence   See LICENCE.md for license details.
 */

namespace AmeliaBooking\Infrastructure\WP\EventListeners\Booking\Appointment;

use AmeliaBooking\Application\Commands\CommandResult;
use AmeliaBooking\Application\Services\Booking\BookingApplicationService;
use AmeliaBooking\Application\Services\Integration\ApplicationIntegrationService;
use AmeliaBooking\Application\Services\Notification\ApplicationNotificationService;
use AmeliaBooking\Application\Services\WebHook\AbstractWebHookApplicationService;
use AmeliaBooking\Domain\Common\Exceptions\InvalidArgumentException;
use AmeliaBooking\Domain\Entity\Entities;
use AmeliaBooking\Domain\Factory\Booking\Appointment\AppointmentFactory;
use AmeliaBooking\Domain\ValueObjects\String\BookingStatus;
use AmeliaBooking\Domain\Collection\Collection;
use AmeliaBooking\Domain\Factory\Booking\Appointment\CustomerBookingFactory;
use AmeliaBooking\Domain\Entity\Booking\Appointment\CustomerBooking;
use AmeliaBooking\Domain\ValueObjects\BooleanValueObject;
use AmeliaBooking\Infrastructure\Common\Container;
use AmeliaBooking\Infrastructure\Common\Exceptions\NotFoundException;
use AmeliaBooking\Infrastructure\Common\Exceptions\QueryExecutionException;
use Exception;

/**
 * Class BookingApprovedEventHandler
 *
 * @package AmeliaBooking\Infrastructure\WP\EventListeners\Booking\Appointment
 */
class BookingApprovedEventHandler
{
    /** @var string */
    public const BOOKING_APPROVED = 'bookingApproved';

    /** @var string */
    public const BOOKING_STATUS_UPDATED = 'bookingStatusUpdated';


    /**
     * @param CommandResult $commandResult
     * @param Container     $container
     *
     * @throws NotFoundException
     * @throws InvalidArgumentException
     * @throws QueryExecutionException
     * @throws Exception
     */
    public static function handle($commandResult, $container): void
    {
        /** @var ApplicationNotificationService $applicationNotificationService */
        $applicationNotificationService = $container->get('application.notification.service');
        /** @var ApplicationIntegrationService $applicationIntegrationService */
        $applicationIntegrationService = $container->get('application.integration.service');
        /** @var AbstractWebHookApplicationService $webHookService */
        $webHookService = $container->get('application.webHook.service');
        /** @var BookingApplicationService $bookingApplicationService */
        $bookingApplicationService = $container->get('application.booking.booking.service');

        $appointment = $commandResult->getData()[Entities::APPOINTMENT];

        $reservationObject = AppointmentFactory::create($appointment);

        $bookingApplicationService->setReservationEntities($reservationObject);

        $applicationIntegrationService->handleAppointment(
            $reservationObject,
            $appointment,
            ApplicationIntegrationService::BOOKING_APPROVED,
            [
                ApplicationIntegrationService::SKIP_LESSON_SPACE => true,
            ]
        );

        $booking = $commandResult->getData()[Entities::BOOKING];

        foreach ($appointment['bookings'] as $appointmentBooking) {
            if ($appointmentBooking['id'] === $booking['id'] && !empty($appointmentBooking['payments'])) {
                $booking['payments'] = $appointmentBooking['payments'];

                break;
            }
        }


        /** @var Collection $waitingBookings */
        $waitingBookings = new Collection();

        /** @var CustomerBooking $bookingObject */
        $bookingObject = CustomerBookingFactory::create($booking);

        $bookingObject->setChangedStatus(new BooleanValueObject(true));

        $waitingBookings->addItem($bookingObject);

        $applicationNotificationService->sendAppointmentCustomersStatusNotifications(
            $reservationObject,
            $waitingBookings,
            [
                'sendIcs' => true,
            ]
        );

        if ($commandResult->getData()['appointmentStatusChanged'] === true) {
            /** @var Collection $approvedBookings */
            $approvedBookings = new Collection();

            /** @var CustomerBooking $customerBooking */
            foreach ($reservationObject->getBookings()->getItems() as $customerBooking) {
                if (
                    $customerBooking->getStatus()->getValue() === BookingStatus::APPROVED &&
                    $customerBooking->getId()->getValue() !== $bookingObject->getId()->getValue()
                ) {
                    $customerBooking->setChangedStatus(new BooleanValueObject(true));
                    $approvedBookings->addItem($customerBooking);
                }
            }

            $applicationNotificationService->sendAppointmentProviderStatusNotifications(
                $reservationObject,
                $bookingObject
            );

            $applicationNotificationService->sendAppointmentCustomersStatusNotifications(
                $reservationObject,
                $approvedBookings,
                [
                    'sendIcs' => true,
                ]
            );
        }

        $webHookService->process(self::BOOKING_STATUS_UPDATED, $appointment, [$booking]);
    }
}
