<?php

/**
 * @copyright © Melograno Ventures. All rights reserved.
 * @licence   See LICENCE.md for license details.
 */

namespace AmeliaBooking\Infrastructure\WP\EventListeners\Booking\Appointment;

use AmeliaBooking\Application\Commands\CommandResult;
use AmeliaBooking\Application\Services\Booking\BookingApplicationService;
use AmeliaBooking\Application\Services\Integration\ApplicationIntegrationService;
use AmeliaBooking\Application\Services\Mobile\PushNotificationService;
use AmeliaBooking\Application\Services\Notification\ApplicationNotificationService;
use AmeliaBooking\Application\Services\WebHook\AbstractWebHookApplicationService;
use AmeliaBooking\Domain\Collection\Collection;
use AmeliaBooking\Domain\Common\Exceptions\InvalidArgumentException;
use AmeliaBooking\Domain\Entity\Booking\Appointment\Appointment;
use AmeliaBooking\Domain\Entity\Entities;
use AmeliaBooking\Domain\Factory\Booking\Appointment\AppointmentFactory;
use AmeliaBooking\Domain\Services\DateTime\DateTimeService;
use AmeliaBooking\Domain\Services\Mobile\MobileNotificationPreferences;
use AmeliaBooking\Domain\Services\Settings\SettingsService;
use AmeliaBooking\Domain\ValueObjects\BooleanValueObject;
use AmeliaBooking\Infrastructure\Common\Container;
use AmeliaBooking\Infrastructure\Common\Exceptions\NotFoundException;
use AmeliaBooking\Infrastructure\Common\Exceptions\QueryExecutionException;
use Exception;

/**
 * Class AppointmentAddedEventHandler
 *
 * @package AmeliaBooking\Infrastructure\WP\EventListeners\Booking\Appointment
 */
class AppointmentAddedEventHandler
{
    /** @var string */
    public const APPOINTMENT_ADDED = 'appointmentAdded';

    /** @var string */
    public const BOOKING_ADDED = 'bookingAdded';

    /** @var string */
    public const STAGE_INTEGRATIONS = 'integrations';

    /** @var string */
    public const STAGE_NOTIFICATIONS = 'notifications';

    /** @var string */
    public const STAGE_WEBHOOKS = 'webhooks';

    /**
     * @param CommandResult $commandResult
     * @param Container     $container
     * @param string[]      $completedStages Stages an earlier, interrupted run already finished.
     * @param callable|null $stageDone       Called with the stage name after each stage.
     *
     * @throws NotFoundException
     * @throws QueryExecutionException
     * @throws InvalidArgumentException
     * @throws Exception
     */
    public static function handle(
        $commandResult,
        $container,
        array $completedStages = [],
        ?callable $stageDone = null
    ): void {
        $runIntegrations = !in_array(self::STAGE_INTEGRATIONS, $completedStages, true);

        /** @var ApplicationNotificationService $applicationNotificationService */
        $applicationNotificationService = $container->get('application.notification.service');
        /** @var ApplicationIntegrationService $applicationIntegrationService */
        $applicationIntegrationService = $container->get('application.integration.service');
        /** @var SettingsService $settingsService */
        $settingsService = $container->get('domain.settings.service');
        /** @var AbstractWebHookApplicationService $webHookService */
        $webHookService = $container->get('application.webHook.service');
        /** @var BookingApplicationService $bookingApplicationService */
        $bookingApplicationService = $container->get('application.booking.booking.service');
        /** @var PushNotificationService $pushNotificationService */
        $pushNotificationService = $container->get('application.mobile.pushNotification.service');

        $recurringData = $commandResult->getData()['recurring'] ?? [];

        $appointment = $commandResult->getData()[Entities::APPOINTMENT];

        $newCustomersIds = [];

        foreach ($appointment['bookings'] as $booking) {
            if (!empty($booking['isNew']) && !empty($booking['customerId'])) {
                $newCustomersIds[$booking['customerId']] = true;
            }
        }

        foreach ($recurringData as $recurringAppointment) {
            foreach ($recurringAppointment[Entities::APPOINTMENT]['bookings'] as $booking) {
                if (!empty($booking['isNew']) && !empty($booking['customerId'])) {
                    $newCustomersIds[$booking['customerId']] = true;
                }
            }
        }

        /** @var Appointment $appointmentObject */
        $appointmentObject = AppointmentFactory::create($appointment);

        /** @var Collection $appointments */
        $appointments = new Collection();

        /** @var Collection $recurringAppointmentsObjects */
        $recurringAppointmentsObjects = new Collection();

        $bookingApplicationService->setAppointmentEntities($appointmentObject, $appointments);

        $appointments->addItem($appointmentObject, $appointmentObject->getId()->getValue(), true);

        $pastAppointment = $appointmentObject->getBookingStart()->getValue() < DateTimeService::getNowDateTimeObject();

        $allPastAppointments = $pastAppointment;

        if ($runIntegrations) {
            $applicationIntegrationService->handleAppointment(
                $appointmentObject,
                $appointment,
                ApplicationIntegrationService::APPOINTMENT_ADDED,
                [
                    ApplicationIntegrationService::SKIP_ZOOM_MEETING => $pastAppointment,
                ]
            );
        }

        foreach ($recurringData as $key => $recurringReservationData) {
            /** @var Appointment $recurringReservationObject */
            $recurringReservationObject = AppointmentFactory::create($recurringReservationData[Entities::APPOINTMENT]);

            $bookingApplicationService->setAppointmentEntities($recurringReservationObject, $appointments);

            $appointments->addItem($recurringReservationObject, $recurringReservationObject->getId()->getValue(), true);

            $recurringAppointmentsObjects->addItem($recurringReservationObject, $recurringReservationObject->getId()->getValue(), true);

            $pastRecurringAppointment = $recurringReservationObject->getBookingStart()->getValue() < DateTimeService::getNowDateTimeObject();

            $allPastAppointments = $allPastAppointments && $pastRecurringAppointment;

            if ($runIntegrations) {
                $applicationIntegrationService->handleAppointment(
                    $recurringReservationObject,
                    $recurringData[$key][Entities::APPOINTMENT],
                    ApplicationIntegrationService::BOOKING_ADDED,
                    [
                        ApplicationIntegrationService::SKIP_ZOOM_MEETING => $pastRecurringAppointment,
                        ApplicationIntegrationService::SKIP_LESSON_SPACE => $pastRecurringAppointment,
                    ]
                );
            }
        }

        if ($runIntegrations && $stageDone) {
            $stageDone(self::STAGE_INTEGRATIONS);
        }

        $appointment['recurring'] = $recurringData;

        $isCart = !empty($commandResult->getData()['isCart']);

        $isRecurring = empty($commandResult->getData()['isCart']) && !empty($recurringData);

        if (!in_array(self::STAGE_NOTIFICATIONS, $completedStages, true)) {
            if (!$allPastAppointments && !$isCart && !$isRecurring) {
                $applicationNotificationService->sendAppointmentProviderStatusNotifications(
                    $appointmentObject,
                    null,
                    [
                        'sendIcs'  => true,
                        'sendPush' => false,
                    ]
                );

                $applicationNotificationService->sendAppointmentCustomersStatusNotifications(
                    $appointmentObject,
                    $appointmentObject->getBookings(),
                    [
                        'sendInvoice'     => $settingsService->isFeatureEnabled('invoices')
                            && !empty($settingsService->getSetting('notifications', 'sendInvoice')),
                        'sendIcs'         => true,
                        'notifyCustomers' => $appointmentObject->isNotifyParticipants(),
                    ]
                );
            } elseif (!$allPastAppointments && $isCart) {
                $applicationNotificationService->sendCartNotifications(
                    $appointments
                );
            } elseif (!$allPastAppointments && $isRecurring) {
                $applicationNotificationService->sendRecurringNotifications(
                    $appointmentObject,
                    $recurringAppointmentsObjects
                );
            }

            // send push notifications
            if (!$allPastAppointments && !$isCart) {
                $pushNotificationService->sendFromArray(
                    $appointment,
                    MobileNotificationPreferences::CATEGORY_NEW_BOOKINGS
                );
            }


            // send notifications for all bookings that are booked earlier if their appointment status is changed
            foreach ($recurringData as $key => $recurringReservationData) {
                /** @var Appointment $recurringReservationObject */
                $recurringReservationObject = $appointments->getItem(
                    $recurringReservationData[Entities::APPOINTMENT]['id']
                );

                $pastRecurringAppointment =  $recurringReservationObject->getBookingStart()->getValue() < DateTimeService::getNowDateTimeObject();

                if ($recurringReservationData[Entities::APPOINTMENT]['isChangedStatus'] === true && !$pastRecurringAppointment) {
                    foreach ($recurringReservationData[Entities::APPOINTMENT]['bookings'] as $bookingKey => $recurringReservationBooking) {
                        if (!empty($newCustomersIds[$recurringReservationBooking['customerId']])) {
                            $recurringReservationObject->getBookings()->getItem($bookingKey)->setSkipNotification(
                                new BooleanValueObject(true)
                            );
                        }
                    }

                    $applicationNotificationService->sendAppointmentCustomersStatusNotifications(
                        $recurringReservationObject,
                        $recurringReservationObject->getBookings(),
                        [
                            'sendIcs' => true,
                        ]
                    );

                    $pushNotificationService->sendStatusChange(
                        $recurringData[$key][Entities::APPOINTMENT]
                    );
                }
            }

            if ($stageDone) {
                $stageDone(self::STAGE_NOTIFICATIONS);
            }
        }

        if (in_array(self::STAGE_WEBHOOKS, $completedStages, true)) {
            return;
        }

        $webHookService->process(
            self::BOOKING_ADDED,
            $appointment,
            array_filter(
                $appointment['bookings'],
                function ($booking) {
                    return $booking['isChangedStatus'];
                }
            )
        );

        foreach ($recurringData as $key => $recurringReservationData) {
            $webHookService->process(
                self::BOOKING_ADDED,
                $recurringReservationData[Entities::APPOINTMENT],
                $recurringReservationData[Entities::APPOINTMENT]['bookings']
            );
        }

        if ($stageDone) {
            $stageDone(self::STAGE_WEBHOOKS);
        }
    }
}
