<?php

/**
 * @copyright © Melograno Ventures. All rights reserved.
 * @licence   See LICENCE.md for license details.
 */

namespace AmeliaBooking\Application\Services\Notification;

use AmeliaBooking\Application\Services\Mobile\PushNotificationService;
use AmeliaBooking\Application\Common\Exceptions\AccessDeniedException;
use AmeliaBooking\Domain\Collection\Collection;
use AmeliaBooking\Domain\Common\Exceptions\InvalidArgumentException;
use AmeliaBooking\Domain\Entity\Booking\Appointment\Appointment;
use AmeliaBooking\Domain\Entity\Booking\Event\Event;
use AmeliaBooking\Domain\Entity\Booking\Appointment\CustomerBooking;
use AmeliaBooking\Domain\Services\Mobile\MobileNotificationPreferences;
use AmeliaBooking\Domain\Services\Settings\SettingsService;
use AmeliaBooking\Domain\ValueObjects\String\BookingStatus;
use AmeliaBooking\Domain\ValueObjects\Number\Integer\Id;
use AmeliaBooking\Infrastructure\Common\Container;
use AmeliaBooking\Infrastructure\Common\Exceptions\NotFoundException;
use AmeliaBooking\Infrastructure\Common\Exceptions\QueryExecutionException;

/**
 * Class ApplicationNotificationService
 *
 * @package AmeliaBooking\Application\Services\Notification
 */
class ApplicationNotificationService
{
    /** @var Container $container */
    protected $container;

    /**
     * ApplicationNotificationService constructor.
     *
     * @param Container $container
     */
    public function __construct(Container $container)
    {
        $this->container = $container;
    }

    /**
     * @param Appointment          $appointment
     * @param CustomerBooking|null $booking
     * @param array                $options {
     *     @type bool $logNotification
     *     @type bool $sendPush
     * }
     *
     * @throws InvalidArgumentException
     * @throws QueryExecutionException
     */
    public function sendAppointmentProviderStatusNotifications($appointment, $booking = null, $options = []): void
    {
        $logNotification = $options['logNotification'] ?? true;
        $sendIcs         = $options['sendIcs'] ?? false;
        $sendPush        = $options['sendPush'] ?? true;

        /** @var SettingsService $settingsService */
        $settingsService = $this->container->get('domain.settings.service');

        /** @var AppointmentNotificationService $appointmentNotificationService */
        $appointmentNotificationService = $this->container->get('application.notification.appointment.service');

        /** @var EmailNotificationService $emailNotificationService */
        $emailNotificationService = $this->container->get('application.emailNotification.service');

        /** @var SMSNotificationService $smsNotificationService */
        $smsNotificationService = $this->container->get('application.smsNotification.service');

        /** @var AbstractWhatsAppNotificationService $whatsAppNotificationService */
        $whatsAppNotificationService = $this->container->get('application.whatsAppNotification.service');

        $appointmentNotificationService->sendProviderStatusNotifications(
            $emailNotificationService,
            $appointment,
            $logNotification,
            $sendIcs
        );

        if ($settingsService->getSetting('notifications', 'smsSignedIn') === true) {
            $appointmentNotificationService->sendProviderStatusNotifications(
                $smsNotificationService,
                $appointment,
                $logNotification,
                false
            );
        }

        if ($whatsAppNotificationService->checkRequiredFields()) {
            $appointmentNotificationService->sendProviderStatusNotifications(
                $whatsAppNotificationService,
                $appointment,
                $logNotification,
                false
            );
        }

        if ($sendPush) {
            /** @var PushNotificationService $pushService */
            $pushService = $this->container->get('application.mobile.pushNotification.service');

            $pushService->sendStatusChange($appointment->toArray(), $booking ? $booking->toArray() : null);
        }
    }

    /**
     * The employee who was just assigned gets the same push as a new booking.
     * Pass the booking that moved in when the appointment already had others,
     * so the push names that customer rather than the whole group.
     *
     * @param Appointment          $appointment
     * @param CustomerBooking|null $booking
     *
     * @return void
     */
    public function sendAppointmentAssignedNotification($appointment, $booking = null): void
    {
        $activeStatuses = [BookingStatus::APPROVED, BookingStatus::PENDING];

        if (
            !in_array($appointment->getStatus()->getValue(), $activeStatuses, true)
            || ($booking && !in_array($booking->getStatus()->getValue(), $activeStatuses, true))
        ) {
            return;
        }

        /** @var PushNotificationService $pushService */
        $pushService = $this->container->get('application.mobile.pushNotification.service');
        $pushService->sendFromArray(
            $appointment->toArray(),
            MobileNotificationPreferences::CATEGORY_NEW_BOOKINGS,
            $booking ? $booking->toArray() : null
        );
    }

    /**
     * @param Appointment $appointment
     * @param Collection  $recurringAppointments
     * @param array       $options {
     *     @type bool $logNotification
     *     @type bool $sendInvoice
     *     @type bool $sendIcs
     * }
     *
     * @throws QueryExecutionException
     * @throws InvalidArgumentException
     */
    public function sendRecurringNotifications($appointment, $recurringAppointments, $options = []): void
    {
        $logNotification = $options['logNotification'] ?? true;
        $sendInvoice     = $options['sendInvoice'] ?? true;
        $sendIcs         = $options['sendIcs'] ?? true;

        /** @var SettingsService $settingsService */
        $settingsService = $this->container->get('domain.settings.service');

        /** @var AppointmentNotificationService $appointmentNotificationService */
        $appointmentNotificationService = $this->container->get('application.notification.appointment.service');

        /** @var EmailNotificationService $emailNotificationService */
        $emailNotificationService = $this->container->get('application.emailNotification.service');

        /** @var SMSNotificationService $smsNotificationService */
        $smsNotificationService = $this->container->get('application.smsNotification.service');

        /** @var AbstractWhatsAppNotificationService $whatsAppNotificationService */
        $whatsAppNotificationService = $this->container->get('application.whatsAppNotification.service');

        $appointmentNotificationService->sendRecurringNotifications(
            $emailNotificationService,
            $appointment,
            $recurringAppointments,
            $logNotification,
            $sendInvoice,
            $sendIcs
        );

        if ($settingsService->getSetting('notifications', 'smsSignedIn') === true) {
            $appointmentNotificationService->sendRecurringNotifications(
                $smsNotificationService,
                $appointment,
                $recurringAppointments,
                $logNotification,
                false,
                false
            );
        }

        if ($whatsAppNotificationService->checkRequiredFields()) {
            $appointmentNotificationService->sendRecurringNotifications(
                $whatsAppNotificationService,
                $appointment,
                $recurringAppointments,
                $logNotification,
                false,
                false
            );
        }
    }

    /**
     * @param Collection $appointments
     * @param array      $options {
     *     @type bool $logNotification
     *     @type bool $sendInvoice
     *     @type bool $sendIcs
     * }
     *
     * @throws QueryExecutionException
     * @throws InvalidArgumentException
     */
    public function sendCartNotifications($appointments, $options = []): void
    {
        $logNotification = $options['logNotification'] ?? true;
        $sendInvoice     = $options['sendInvoice'] ?? true;
        $sendIcs         = $options['sendIcs'] ?? true;

        /** @var SettingsService $settingsService */
        $settingsService = $this->container->get('domain.settings.service');

        /** @var AppointmentNotificationService $appointmentNotificationService */
        $appointmentNotificationService = $this->container->get('application.notification.appointment.service');

        /** @var EmailNotificationService $emailNotificationService */
        $emailNotificationService = $this->container->get('application.emailNotification.service');

        /** @var SMSNotificationService $smsNotificationService */
        $smsNotificationService = $this->container->get('application.smsNotification.service');

        /** @var AbstractWhatsAppNotificationService $whatsAppNotificationService */
        $whatsAppNotificationService = $this->container->get('application.whatsAppNotification.service');

        $appointmentNotificationService->sendCartNotifications(
            $emailNotificationService,
            $appointments,
            $logNotification,
            $sendInvoice,
            $sendIcs
        );

        if ($settingsService->getSetting('notifications', 'smsSignedIn') === true) {
            $appointmentNotificationService->sendCartNotifications(
                $smsNotificationService,
                $appointments,
                $logNotification,
                false,
                false
            );
        }

        if ($whatsAppNotificationService->checkRequiredFields()) {
            $appointmentNotificationService->sendCartNotifications(
                $whatsAppNotificationService,
                $appointments,
                $logNotification,
                false,
                false
            );
        }
    }

    /**
     * @param Appointment $appointment
     * @param Collection  $bookings
     * @param array       $options {
     *     @type bool $logNotification
     *     @type bool $isBackend
     *     @type bool $sendInvoice
     *     @type bool $sendIcs
     *     @type bool $notifyCustomers
     * }
     *
     * @throws InvalidArgumentException
     * @throws QueryExecutionException
     * @throws NotFoundException
     * @throws AccessDeniedException
     */
    public function sendAppointmentCustomersStatusNotifications($appointment, $bookings, $options = []): void
    {
        $logNotification  = $options['logNotification'] ?? true;
        $isBackend        = $options['isBackend'] ?? true;
        $sendInvoice      = $options['sendInvoice'] ?? false;
        $sendIcs          = $options['sendIcs'] ?? false;
        $notifyCustomers  = $options['notifyCustomers'] ?? true;

        /** @var SettingsService $settingsService */
        $settingsService = $this->container->get('domain.settings.service');

        /** @var AppointmentNotificationService $appointmentNotificationService */
        $appointmentNotificationService = $this->container->get('application.notification.appointment.service');

        /** @var EmailNotificationService $emailNotificationService */
        $emailNotificationService = $this->container->get('application.emailNotification.service');

        /** @var SMSNotificationService $smsNotificationService */
        $smsNotificationService = $this->container->get('application.smsNotification.service');

        /** @var AbstractWhatsAppNotificationService $whatsAppNotificationService */
        $whatsAppNotificationService = $this->container->get('application.whatsAppNotification.service');

        $appointmentNotificationService->sendCustomersStatusNotifications(
            $emailNotificationService,
            $appointment,
            $bookings,
            $logNotification,
            $isBackend,
            $sendInvoice,
            $sendIcs,
            $notifyCustomers
        );

        if ($settingsService->getSetting('notifications', 'smsSignedIn') === true) {
            $appointmentNotificationService->sendCustomersStatusNotifications(
                $smsNotificationService,
                $appointment,
                $bookings,
                $logNotification,
                $isBackend,
                $sendInvoice,
                false,
                $notifyCustomers
            );
        }

        if ($whatsAppNotificationService->checkRequiredFields()) {
            $appointmentNotificationService->sendCustomersStatusNotifications(
                $whatsAppNotificationService,
                $appointment,
                $bookings,
                $logNotification,
                $isBackend,
                $sendInvoice,
                false,
                $notifyCustomers
            );
        }
    }

    /**
     * @param Appointment $appointment
     * @param array       $options {
     *     @type bool $notifyProvider
     *     @type bool $notifyCustomers
     *     @type bool $sendPush
     * }
     *
     * @throws QueryExecutionException
     * @throws InvalidArgumentException
     * @throws NotFoundException
     */
    public function sendAppointmentRescheduleNotifications($appointment, $options = []): void
    {
        $notifyProvider  = $options['notifyProvider'] ?? true;
        $notifyCustomers = $options['notifyCustomers'] ?? true;
        $sendPush        = $options['sendPush'] ?? true;

        /** @var SettingsService $settingsService */
        $settingsService = $this->container->get('domain.settings.service');

        /** @var AppointmentNotificationService $appointmentNotificationService */
        $appointmentNotificationService = $this->container->get('application.notification.appointment.service');

        /** @var EmailNotificationService $emailNotificationService */
        $emailNotificationService = $this->container->get('application.emailNotification.service');

        /** @var SMSNotificationService $smsNotificationService */
        $smsNotificationService = $this->container->get('application.smsNotification.service');

        /** @var AbstractWhatsAppNotificationService $whatsAppNotificationService */
        $whatsAppNotificationService = $this->container->get('application.whatsAppNotification.service');

        $appointmentNotificationService->sendRescheduledNotifications(
            $emailNotificationService,
            $appointment,
            $notifyProvider,
            $notifyCustomers
        );

        if ($settingsService->getSetting('notifications', 'smsSignedIn') === true) {
            $appointmentNotificationService->sendRescheduledNotifications(
                $smsNotificationService,
                $appointment,
                $notifyProvider,
                $notifyCustomers
            );
        }

        if ($whatsAppNotificationService->checkRequiredFields()) {
            $appointmentNotificationService->sendRescheduledNotifications(
                $whatsAppNotificationService,
                $appointment,
                $notifyProvider,
                $notifyCustomers
            );
        }

        if ($sendPush && $notifyProvider) {
            /** @var PushNotificationService $pushService */
            $pushService = $this->container->get('application.mobile.pushNotification.service');
            $pushService->sendFromEntity($appointment, MobileNotificationPreferences::CATEGORY_CHANGES);
        }
    }

    /**
     * Wrapper for sending waiting list available spot notifications through all active channels.
     *
     * @param Appointment $appointment
     * @param Collection  $waitingBookings
     *
     * @throws InvalidArgumentException
     * @throws QueryExecutionException
     */
    public function sendWaitingListAvailableSpotNotifications(
        $appointment,
        $waitingBookings
    ): void {
        /** @var SettingsService $settingsService */
        $settingsService = $this->container->get('domain.settings.service');

        /** @var AppointmentNotificationService $appointmentNotificationService */
        $appointmentNotificationService = $this->container->get('application.notification.appointment.service');

        /** @var EmailNotificationService $emailNotificationService */
        $emailNotificationService = $this->container->get('application.emailNotification.service');

        /** @var SMSNotificationService $smsNotificationService */
        $smsNotificationService = $this->container->get('application.smsNotification.service');

        /** @var AbstractWhatsAppNotificationService $whatsAppNotificationService */
        $whatsAppNotificationService = $this->container->get('application.whatsAppNotification.service');

        $appointmentNotificationService->sendWaitingListAvailableSpotNotification(
            $emailNotificationService,
            $appointment,
            $waitingBookings
        );

        if ($settingsService->getSetting('notifications', 'smsSignedIn') === true) {
            $appointmentNotificationService->sendWaitingListAvailableSpotNotification(
                $smsNotificationService,
                $appointment,
                $waitingBookings
            );
        }

        if ($whatsAppNotificationService->checkRequiredFields()) {
            $appointmentNotificationService->sendWaitingListAvailableSpotNotification(
                $whatsAppNotificationService,
                $appointment,
                $waitingBookings
            );
        }
    }

    /**
     * @param Appointment          $appointment
     * @param array                $options {
     *     @type int|null $changedProviderId
     *     @type bool     $notifyProvider
     *     @type bool     $notifyCustomers
     * }
     * @param CustomerBooking|null $booking
     *
     * @throws QueryExecutionException
     * @throws InvalidArgumentException
     */
    public function sendAppointmentUpdatedNotifications($appointment, $options = [], $booking = null): void
    {
        $changedProviderId = $options['changedProviderId'] ?? null;
        $notifyProvider    = $options['notifyProvider'] ?? true;
        $notifyCustomers   = $options['notifyCustomers'] ?? true;

        $appointment->setAssignedEmployeeId(new Id($appointment->getProviderId()->getValue()));

        $this->sendAppointmentUpdatedNotificationsForUserType(
            $appointment,
            $booking,
            false,
            $notifyCustomers
        );

        if ($changedProviderId) {
            $newProviderId = $appointment->getProviderId()->getValue();

            $appointment->setProviderId(new Id($changedProviderId));
        }

        // changedProviderId is the employee who was removed. They still get the
        // email; the push would open an appointment that is no longer theirs.
        $this->sendAppointmentUpdatedNotificationsForUserType(
            $appointment,
            $booking,
            $notifyProvider,
            false,
            !$changedProviderId
        );

        if ($changedProviderId) {
            $appointment->setProviderId(new Id($newProviderId));
        }
    }

    /**
     * @param Appointment          $appointment
     * @param CustomerBooking|null $booking
     * @param bool                 $notifyProvider
     * @param bool                 $notifyCustomers
     * @param bool                 $sendPush
     *
     * @throws QueryExecutionException
     * @throws InvalidArgumentException
     */
    private function sendAppointmentUpdatedNotificationsForUserType(
        $appointment,
        $booking,
        $notifyProvider = true,
        $notifyCustomers = true,
        $sendPush = true
    ): void {
        /** @var SettingsService $settingsService */
        $settingsService = $this->container->get('domain.settings.service');

        /** @var AppointmentNotificationService $appointmentNotificationService */
        $appointmentNotificationService = $this->container->get('application.notification.appointment.service');

        /** @var EmailNotificationService $emailNotificationService */
        $emailNotificationService = $this->container->get('application.emailNotification.service');

        /** @var SMSNotificationService $smsNotificationService */
        $smsNotificationService = $this->container->get('application.smsNotification.service');

        /** @var AbstractWhatsAppNotificationService $whatsAppNotificationService */
        $whatsAppNotificationService = $this->container->get('application.whatsAppNotification.service');

        $appointmentNotificationService->sendUpdatedNotifications(
            $emailNotificationService,
            $appointment,
            $notifyProvider,
            $notifyCustomers
        );

        if ($settingsService->getSetting('notifications', 'smsSignedIn') === true) {
            $appointmentNotificationService->sendUpdatedNotifications(
                $smsNotificationService,
                $appointment,
                $notifyProvider,
                $notifyCustomers
            );
        }

        if ($whatsAppNotificationService->checkRequiredFields()) {
            $appointmentNotificationService->sendUpdatedNotifications(
                $whatsAppNotificationService,
                $appointment,
                $notifyProvider,
                $notifyCustomers
            );
        }

        if (
            $sendPush &&
            $notifyProvider &&
            !$notifyCustomers &&
            $appointment->getStatus()->getValue() === BookingStatus::APPROVED
        ) {
            /** @var PushNotificationService $pushService */
            $pushService = $this->container->get('application.mobile.pushNotification.service');

            $pushService->sendFromArray(
                $appointment->toArray(),
                MobileNotificationPreferences::CATEGORY_CHANGES,
                $booking ? $booking->toArray() : null
            );
        }
    }

    /**
     * @param Event $event
     * @param string $bookingKey
     *
     * @throws InvalidArgumentException
     * @throws QueryExecutionException
     */
    public function sendEventQrNotification($event, $bookingKey): void
    {
        /** @var AppointmentNotificationService $appointmentNotificationService */
        $appointmentNotificationService = $this->container->get('application.notification.appointment.service');

        /** @var EmailNotificationService $emailNotificationService */
        $emailNotificationService = $this->container->get('application.emailNotification.service');

        $appointmentNotificationService->sendQrNotifications(
            $emailNotificationService,
            $event,
            $bookingKey,
            true
        );
    }

    /**
     * @param Event           $event
     * @param CustomerBooking $booking
     * @param array      $options {
     *     @type bool $logNotification
     * }
     */
    public function sendProviderEventBookingCancelledNotifications($event, $booking, $options = []): void
    {
        $logNotification = $options['logNotification'] ?? true;

        /** @var EventNotificationService $eventNotificationService */
        $eventNotificationService = $this->container->get('application.notification.event.service');

        /** @var SettingsService $settingsService */
        $settingsService = $this->container->get('domain.settings.service');

        /** @var EmailNotificationService $emailNotificationService */
        $emailNotificationService = $this->container->get('application.emailNotification.service');

        /** @var SMSNotificationService $smsNotificationService */
        $smsNotificationService = $this->container->get('application.smsNotification.service');

        /** @var AbstractWhatsAppNotificationService $whatsAppNotificationService */
        $whatsAppNotificationService = $this->container->get('application.whatsAppNotification.service');

        $eventNotificationService->sendProviderEventBookingCancelledNotifications(
            $emailNotificationService,
            $event,
            $booking,
            $logNotification
        );

        if ($settingsService->getSetting('notifications', 'smsSignedIn') === true) {
            $eventNotificationService->sendProviderEventBookingCancelledNotifications(
                $smsNotificationService,
                $event,
                $booking,
                $logNotification
            );
        }

        if ($whatsAppNotificationService->checkRequiredFields()) {
            $eventNotificationService->sendProviderEventBookingCancelledNotifications(
                $whatsAppNotificationService,
                $event,
                $booking,
                $logNotification
            );
        }
    }

    /**
     * @param Event           $event
     * @param CustomerBooking $booking
     * @param array      $options {
     *     @type bool $logNotification
     *     @type bool $isBackend
     *     @type bool $sendInvoice
     *     @type bool $sendIcs
     *     @type bool $notifyCustomers
     * }
     *
     * @throws InvalidArgumentException
     * @throws QueryExecutionException
     * @throws NotFoundException
     * @throws AccessDeniedException
     */
    public function sendEventCustomersStatusNotifications($event, $booking, $options = []): void
    {
        $logNotification  = $options['logNotification'] ?? true;
        $isBackend        = $options['isBackend'] ?? true;
        $sendInvoice      = $options['sendInvoice'] ?? false;
        $sendIcs          = $options['sendIcs'] ?? false;
        $notifyCustomers  = $options['notifyCustomers'] ?? true;

        /** @var SettingsService $settingsService */
        $settingsService = $this->container->get('domain.settings.service');

        /** @var EventNotificationService $eventNotificationService */
        $eventNotificationService = $this->container->get('application.notification.event.service');

        /** @var EmailNotificationService $emailNotificationService */
        $emailNotificationService = $this->container->get('application.emailNotification.service');

        /** @var SMSNotificationService $smsNotificationService */
        $smsNotificationService = $this->container->get('application.smsNotification.service');

        /** @var AbstractWhatsAppNotificationService $whatsAppNotificationService */
        $whatsAppNotificationService = $this->container->get('application.whatsAppNotification.service');

        $eventNotificationService->sendCustomersStatusNotifications(
            $emailNotificationService,
            $event,
            $booking,
            $logNotification,
            $isBackend,
            $sendInvoice,
            $sendIcs,
            $notifyCustomers
        );

        if ($settingsService->getSetting('notifications', 'smsSignedIn') === true) {
            $eventNotificationService->sendCustomersStatusNotifications(
                $smsNotificationService,
                $event,
                $booking,
                $logNotification,
                $isBackend,
                $sendInvoice,
                false,
                $notifyCustomers
            );
        }

        if ($whatsAppNotificationService->checkRequiredFields()) {
            $eventNotificationService->sendCustomersStatusNotifications(
                $whatsAppNotificationService,
                $event,
                $booking,
                $logNotification,
                $isBackend,
                $sendInvoice,
                false,
                $notifyCustomers
            );
        }
    }
}
