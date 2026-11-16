<?php

/**
 * @copyright © Melograno Ventures. All rights reserved.
 * @licence   See LICENCE.md for license details.
 */

namespace AmeliaBooking\Infrastructure\WP\EventListeners\Booking\Appointment;

use AmeliaBooking\Application\Commands\CommandResult;
use AmeliaBooking\Application\Services\Booking\BookingApplicationService;
use AmeliaBooking\Application\Services\Notification\ApplicationNotificationService;
use AmeliaBooking\Application\Services\Integration\ApplicationIntegrationService;
use AmeliaBooking\Application\Services\WaitingList\WaitingListService;
use AmeliaBooking\Domain\ValueObjects\String\BookingStatus;
use AmeliaBooking\Application\Services\WebHook\AbstractWebHookApplicationService;
use AmeliaBooking\Domain\Common\Exceptions\InvalidArgumentException;
use AmeliaBooking\Domain\Entity\Entities;
use AmeliaBooking\Domain\Collection\Collection;
use AmeliaBooking\Domain\Entity\Booking\Appointment\Appointment;
use AmeliaBooking\Domain\Entity\Booking\Appointment\CustomerBooking;
use AmeliaBooking\Domain\Factory\Booking\Appointment\AppointmentFactory;
use AmeliaBooking\Domain\Factory\Booking\Appointment\CustomerBookingFactory;
use AmeliaBooking\Infrastructure\Common\Container;
use AmeliaBooking\Infrastructure\Common\Exceptions\NotFoundException;
use AmeliaBooking\Infrastructure\Common\Exceptions\QueryExecutionException;
use Exception;

/**
 * Class BookingCanceledEventHandler
 *
 * @package AmeliaBooking\Infrastructure\WP\EventListeners\Booking\Appointment
 */
class BookingCanceledEventHandler
{
    /** @var string */
    public const BOOKING_CANCELED = 'bookingCanceled';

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
        /** @var WaitingListService $waitingListService */
        $waitingListService = $container->get('application.waitingList.service');
        /** @var AbstractWebHookApplicationService $webHookService */
        $webHookService = $container->get('application.webHook.service');
        /** @var BookingApplicationService $bookingApplicationService */
        $bookingApplicationService = $container->get('application.booking.booking.service');

        $appointmentArray = $commandResult->getData()[Entities::APPOINTMENT];

        /** @var CustomerBooking $booking */
        $booking = CustomerBookingFactory::create($commandResult->getData()[Entities::BOOKING]);

        /** @var Collection $bookings */
        $bookings = new Collection();

        $bookings->addItem($booking);

        /** @var Appointment $appointment */
        $appointment = AppointmentFactory::create($appointmentArray);

        $bookingApplicationService->setReservationEntities($appointment);

        // Integration
        $applicationIntegrationService->handleAppointment(
            $appointment,
            $appointmentArray,
            ApplicationIntegrationService::BOOKING_CANCELED,
            [
                ApplicationIntegrationService::SKIP_LESSON_SPACE => true,
            ]
        );

        // Waiting list
        $waitingListService->sendAvailableSpotNotifications($appointment);

        // Notifications
        $applicationNotificationService->sendAppointmentCustomersStatusNotifications(
            $appointment,
            $bookings
        );

        // Status changed
        if ($commandResult->getData()['appointmentStatusChanged']) {
            /** @var Collection $changedStatusBookings */
            $changedStatusBookings = new Collection();

            /** @var CustomerBooking $appointmentBooking */
            foreach ($appointment->getBookings()->getItems() as $appointmentBooking) {
                if ($appointmentBooking->getId()->getValue() !== $booking->getId()->getValue()) {
                    $changedStatusBookings->addItem($appointmentBooking);
                }
            }

            $applicationNotificationService->sendAppointmentCustomersStatusNotifications(
                $appointment,
                $changedStatusBookings,
            );

            $applicationNotificationService->sendAppointmentProviderStatusNotifications(
                $appointment,
                $booking
            );
        } else {
            $applicationNotificationService->sendAppointmentUpdatedNotifications(
                $appointment,
                [
                    'notifyProvider'  => $appointment->getStatus()->getValue() === BookingStatus::APPROVED,
                    'notifyCustomers' => false,
                ],
                $booking
            );
        }

        $webHookService->process(self::BOOKING_CANCELED, $appointmentArray, [$booking->toArray()]);
    }
}
