<?php

/**
 * @copyright © Melograno Ventures. All rights reserved.
 * @licence   See LICENCE.md for license details.
 */

namespace AmeliaBooking\Application\Services\Notification;

use AmeliaBooking\Application\Common\Exceptions\AccessDeniedException;
use AmeliaBooking\Application\Services\Booking\IcsApplicationService;
use AmeliaBooking\Application\Services\Invoice\AbstractInvoiceApplicationService;
use AmeliaBooking\Application\Services\Payment\PaymentApplicationService;
use AmeliaBooking\Domain\Collection\Collection;
use AmeliaBooking\Domain\Common\Exceptions\InvalidArgumentException;
use AmeliaBooking\Domain\Entity\Bookable\Service\Service;
use AmeliaBooking\Domain\Entity\Booking\Appointment\Appointment;
use AmeliaBooking\Domain\Entity\Booking\Appointment\CustomerBooking;
use AmeliaBooking\Domain\Entity\Booking\Event\Event;
use AmeliaBooking\Domain\Entity\Entities;
use AmeliaBooking\Domain\Entity\Holder\RecurringAppointmentsHolder;
use AmeliaBooking\Domain\Entity\Holder\CartAppointmentsHolder;
use AmeliaBooking\Domain\Entity\Holder\AppointmentHolder;
use AmeliaBooking\Domain\Entity\Notification\Notification;
use AmeliaBooking\Domain\Entity\Payment\Payment;
use AmeliaBooking\Domain\Entity\User\Customer;
use AmeliaBooking\Domain\Services\Settings\SettingsService;
use AmeliaBooking\Domain\ValueObjects\String\BookingStatus;
use AmeliaBooking\Domain\ValueObjects\String\NotificationStatus;
use AmeliaBooking\Infrastructure\Common\Container;
use AmeliaBooking\Infrastructure\Common\Exceptions\NotFoundException;
use AmeliaBooking\Infrastructure\Common\Exceptions\QueryExecutionException;
use AmeliaBooking\Infrastructure\Repository\Bookable\Service\ServiceRepository;
use AmeliaBooking\Infrastructure\Repository\User\CustomerRepository;

/**
 * Class AppointmentNotificationService
 *
 * @package AmeliaBooking\Application\Services\Notification
 */
class AppointmentNotificationService
{
    /**
     * @var Container
     */
    protected $container;

    /**
     * AppointmentNotificationService constructor.
     *
     * @param Container $container
     */
    public function __construct(Container $container)
    {
        $this->container = $container;
    }

    /**
     * @param AbstractNotificationService $notificationService
     * @param Appointment                 $appointment
     * @param bool                        $logNotification
     * @param bool                        $sendIcs
     *
     * @throws InvalidArgumentException
     * @throws QueryExecutionException
     */
    public function sendProviderStatusNotifications(
        $notificationService,
        $appointment,
        $logNotification = true,
        $sendIcs = false
    ): void {
        $appointmentArray = $appointment->toArray();
        $appointmentArray['sendCF'] = true;

        /** @var IcsApplicationService $icsService */
        $icsService = $this->container->get('application.ics.service');

        /** @var Collection $providerNotifications */
        $providerNotifications = $notificationService->getByNameAndType(
            "provider_appointment_{$appointment->getStatus()->getValue()}",
            $notificationService->getType()
        );

        $sendDefault = $notificationService->sendDefault($providerNotifications, $appointmentArray);

        /** @var Notification $providerNotification */
        foreach ($providerNotifications->getItems() as $providerNotification) {
            if (
                $providerNotification->getStatus()->getValue() === NotificationStatus::ENABLED &&
                $notificationService->checkCustom($providerNotification, $appointmentArray, $sendDefault)
            ) {
                $notificationService->sendNotification(
                    $appointmentArray,
                    $providerNotification,
                    $logNotification,
                    null,
                    null,
                    null,
                    $sendIcs ? $icsService->getAppointmentIcsCalendars(
                        $appointment
                    ) : []
                );
            }
        }
    }

    /**
     * @param AbstractNotificationService $notificationService
     * @param Appointment                 $appointment
     * @param Collection                  $bookings
     * @param bool                        $logNotification
     * @param bool                        $isBackend
     * @param bool                        $sendInvoice
     * @param bool                        $sendIcs
     * @param bool                        $notifyCustomers
     *
     * @throws InvalidArgumentException
     * @throws QueryExecutionException
     * @throws NotFoundException
     * @throws AccessDeniedException
     */
    public function sendCustomersStatusNotifications(
        $notificationService,
        $appointment,
        $bookings,
        $logNotification = true,
        $isBackend = true,
        $sendInvoice = false,
        $sendIcs = false,
        $notifyCustomers = true
    ): void {
        /** @var AbstractInvoiceApplicationService $invoiceService */
        $invoiceService = $this->container->get('application.invoice.service');

        /** @var IcsApplicationService $icsService */
        $icsService = $this->container->get('application.ics.service');

        /** @var SettingsService $settingsService */
        $settingsService = $this->container->get('domain.settings.service');

        /** @var Collection $statusNotifications */
        $statusNotifications = new Collection();

        $sendInvoice = $sendInvoice && $settingsService->isFeatureEnabled('invoices') && $settingsService->getSetting('notifications', 'sendInvoice');

        /** @var CustomerBooking $booking */
        foreach ($bookings->getItems() as $bookingKey => $booking) {
            if (
                (
                    !$booking->getSkipNotification() ||
                    !$booking->getSkipNotification()->getValue()
                ) &&
                $booking->isChangedStatus() &&
                $booking->isChangedStatus()->getValue()
            ) {
                $notificationStatus = $appointment->getStatus()->getValue() === BookingStatus::PENDING &&
                (
                    $booking->getStatus()->getValue() === BookingStatus::APPROVED ||
                    $booking->getStatus()->getValue() === BookingStatus::PENDING
                )
                    ? BookingStatus::PENDING
                    : $booking->getStatus()->getValue();

                if (!$statusNotifications->keyExists($notificationStatus)) {
                    $statusNotifications->addItem(
                        $notificationService->getByNameAndType(
                            "customer_appointment_{$notificationStatus}",
                            $notificationService->getType()
                        ),
                        $notificationStatus
                    );
                }

                /** @var Collection $customerNotifications */
                $customerNotifications = $statusNotifications->getItem($notificationStatus);

                $sendDefault = $notificationService->sendDefault($customerNotifications, $appointment->toArray());

                /** @var Notification $customerNotification */
                foreach ($customerNotifications->getItems() as $customerNotification) {
                    if (
                        $customerNotification->getStatus()->getValue() === NotificationStatus::ENABLED &&
                        $notificationService->checkCustom(
                            $customerNotification,
                            $appointment->toArray(),
                            $sendDefault
                        ) && $notifyCustomers
                    ) {
                        if (
                            $customerNotification->getContent() &&
                            $customerNotification->getContent()->getValue() &&
                            strpos($customerNotification->getContent()->getValue(), '%payment_link_') !== false
                        ) {
                            $this->setPaymentLink($appointment, $bookingKey);
                        }

                        if ($sendIcs) {
                            /** @var Collection $appointments */
                            $appointments = new Collection();

                            $appointments->addItem($appointment);

                            $booking->setIcsFiles(
                                $icsService->getCustomerAppointmentsIcsCalendars(
                                    $booking->getCustomerId()->getValue(),
                                    $appointments
                                )
                            );
                        }

                        $notificationService->sendNotification(
                            array_merge(
                                $appointment->toArray(),
                                [
                                    'bookings'  => $bookings->toArray(),
                                    'isBackend' => $isBackend,
                                ]
                            ),
                            $customerNotification,
                            $logNotification,
                            $bookingKey,
                            null,
                            (
                                $sendInvoice &&
                                $booking->getPayments()->length() &&
                                $booking->getPayments()->keyExists(0) &&
                                $booking->getStatus()->getValue() !== BookingStatus::WAITING
                            )
                            ? $invoiceService->generateInvoice(
                                $booking->getPayments()->getItem(0)->getId()->getValue()
                            )
                            : null
                        );
                    }
                }
            }
        }
    }

    /**
     * @param AbstractNotificationService $notificationService
     * @param Appointment                 $appointment
     * @param bool                        $notifyProvider
     * @param bool                        $notifyCustomers
     *
     * @throws QueryExecutionException
     * @throws InvalidArgumentException
     * @throws NotFoundException
     */
    public function sendRescheduledNotifications(
        $notificationService,
        $appointment,
        $notifyProvider = true,
        $notifyCustomers = true
    ): void {
        if ($notifyProvider) {
            /** @var Collection $providerNotifications */
            $providerNotifications = $notificationService->getByNameAndType(
                "provider_appointment_rescheduled",
                $notificationService->getType()
            );

            $sendDefault = $notificationService->sendDefault($providerNotifications, $appointment->toArray());

            /** @var Notification $providerNotification */
            foreach ($providerNotifications->getItems() as $providerNotification) {
                if (
                    $providerNotification->getStatus()->getValue() === NotificationStatus::ENABLED &&
                    $notificationService->checkCustom($providerNotification, $appointment->toArray(), $sendDefault)
                ) {
                    $notificationService->sendNotification(
                        $appointment->toArray(),
                        $providerNotification,
                        true
                    );
                }
            }
        }

        if ($notifyCustomers && $appointment->isNotifyParticipants()) {
            /** @var Collection $customerNotifications */
            $customerNotifications = $notificationService->getByNameAndType(
                "customer_appointment_rescheduled",
                $notificationService->getType()
            );

            $sendDefault = $notificationService->sendDefault($customerNotifications, $appointment->toArray());

            /** @var Notification $customerNotification */
            foreach ($customerNotifications->getItems() as $customerNotification) {
                if (
                    $customerNotification->getStatus()->getValue() === NotificationStatus::ENABLED &&
                    $notificationService->checkCustom($customerNotification, $appointment->toArray(), $sendDefault)
                ) {
                    /** @var CustomerBooking $booking */
                    foreach ($appointment->getBookings()->getItems() as $bookingKey => $booking) {
                        if (
                            (!$booking->isNew() || !$booking->isNew()->getValue()) &&
                            (
                                $booking->getStatus()->getValue() === BookingStatus::APPROVED ||
                                $booking->getStatus()->getValue() === BookingStatus::PENDING
                            )
                        ) {
                            if (
                                $customerNotification->getContent() &&
                                $customerNotification->getContent()->getValue() &&
                                strpos($customerNotification->getContent()->getValue(), '%payment_link_') !== false
                            ) {
                                $this->setPaymentLink($appointment, $bookingKey);
                            }

                            $notificationService->sendNotification(
                                $appointment->toArray(),
                                $customerNotification,
                                true,
                                $bookingKey
                            );
                        }
                    }
                }
            }
        }
    }

    /**
     * Send waiting list available spot notifications.
     * Triggered when a booking for an approved appointment is canceled and there are waiting bookings.
     * Sends one notification to provider and one to each waiting customer.
     *
     * @param AbstractNotificationService $notificationService
     * @param Appointment $appointment
     * @param Collection $waitingBookings Collection of CustomerBooking objects with status 'waiting'
     *
     * @throws InvalidArgumentException
     * @throws QueryExecutionException
     */
    public function sendWaitingListAvailableSpotNotification(
        $notificationService,
        $appointment,
        $waitingBookings
    ): void {
        if (!$waitingBookings->length()) {
            return;
        }

        // Provider notification (single)
        /** @var Collection $providerNotifications */
        $providerNotifications = $notificationService->getByNameAndType(
            'provider_appointment_waiting_available_spot',
            $notificationService->getType()
        );

        $sendDefaultProvider = $notificationService->sendDefault($providerNotifications, $appointment->toArray());

        /** @var Notification $providerNotification */
        foreach ($providerNotifications->getItems() as $providerNotification) {
            if (
                $providerNotification->getStatus()->getValue() === NotificationStatus::ENABLED &&
                $notificationService->checkCustom($providerNotification, $appointment->toArray(), $sendDefaultProvider)
            ) {
                $notificationService->sendNotification(
                    $appointment->toArray(),
                    $providerNotification,
                    true
                );
            }
        }

        // Customer notifications (each waiting booking)
        /** @var Collection $customerNotifications */
        $customerNotifications = $notificationService->getByNameAndType(
            'customer_appointment_waiting_available_spot',
            $notificationService->getType()
        );

        $sendDefaultCustomer = $notificationService->sendDefault($customerNotifications, $appointment->toArray());

        /** @var Notification $customerNotification */
        foreach ($customerNotifications->getItems() as $customerNotification) {
            if (
                $customerNotification->getStatus()->getValue() === NotificationStatus::ENABLED &&
                $notificationService->checkCustom($customerNotification, $appointment->toArray(), $sendDefaultCustomer)
            ) {
                /** @var CustomerBooking $waitingBooking */
                foreach ($waitingBookings->getItems() as $waitingBooking) {
                    $bookingKey = null;

                    /** @var CustomerBooking $appBooking */
                    foreach ($appointment->getBookings()->getItems() as $appBookingKey => $appBooking) {
                        if ($appBooking->getId()->getValue() === $waitingBooking->getId()->getValue()) {
                            $bookingKey = $appBookingKey;

                            break;
                        }
                    }

                    if ($bookingKey !== null) {
                        if (
                            $customerNotification->getContent() &&
                            $customerNotification->getContent()->getValue() &&
                            strpos($customerNotification->getContent()->getValue(), '%payment_link_') !== false
                        ) {
                            $this->setPaymentLink($appointment, $bookingKey);
                        }

                        $notificationService->sendNotification(
                            array_merge($appointment->toArray(), [
                                'bookings' => $appointment->getBookings()->toArray(),
                            ]),
                            $customerNotification,
                            true,
                            $bookingKey
                        );
                    }
                }
            }
        }
    }

    /**
     * @param AbstractNotificationService $notificationService
     * @param Appointment                 $appointment
     * @param bool                        $notifyProvider
     * @param bool                        $notifyCustomers
     *
     * @throws QueryExecutionException
     * @throws InvalidArgumentException
     * @throws NotFoundException
     */
    public function sendUpdatedNotifications(
        $notificationService,
        $appointment,
        $notifyProvider,
        $notifyCustomers
    ): void {
        if ($notifyProvider) {
            /** @var Collection $providerNotifications */
            $providerNotifications = $notificationService->getByNameAndType(
                "provider_appointment_updated",
                $notificationService->getType()
            );

            $sendDefault = $notificationService->sendDefault($providerNotifications, $appointment->toArray());

            /** @var Notification $providerNotification */
            foreach ($providerNotifications->getItems() as $providerNotification) {
                if (
                    $providerNotification->getStatus()->getValue() === NotificationStatus::ENABLED &&
                    $notificationService->checkCustom($providerNotification, $appointment->toArray(), $sendDefault)
                ) {
                    $appointmentArray = $appointment->toArray();
                    $appointmentArray['sendForAllBookings'] = true;

                    $notificationService->sendNotification(
                        $appointmentArray,
                        $providerNotification,
                        true
                    );
                }
            }
        }

        if ($notifyCustomers && $appointment->isNotifyParticipants()) {
            /** @var Collection $customerNotifications */
            $customerNotifications = $notificationService->getByNameAndType(
                "customer_appointment_updated",
                $notificationService->getType()
            );

            $sendDefault = $notificationService->sendDefault($customerNotifications, $appointment->toArray());

            /** @var Notification $customerNotification */
            foreach ($customerNotifications->getItems() as $customerNotification) {
                if (
                    $customerNotification->getStatus()->getValue() === NotificationStatus::ENABLED &&
                    $notificationService->checkCustom($customerNotification, $appointment->toArray(), $sendDefault)
                ) {
                    /** @var CustomerBooking $booking */
                    foreach ($appointment->getBookings()->getItems() as $bookingKey => $booking) {
                        if (
                            $booking->getStatus()->getValue() === BookingStatus::APPROVED &&
                            (!$booking->isNew() || !$booking->isNew()->getValue()) &&
                            $booking->isUpdated() &&
                            $booking->isUpdated()->getValue()
                        ) {
                            $notificationContent = $customerNotification->getContent()
                                ? $customerNotification->getContent()->getValue()
                                : '';

                            // the customer gets the translation for their language when there is one,
                            // so a placeholder that only a translation has needs the link as well
                            $notificationTranslations = $customerNotification->getTranslations()
                                ? $customerNotification->getTranslations()->getValue()
                                : '';

                            // createPaymentLinks is null when it was never set (front-end bookings, API calls);
                            // only an explicit false/0 (employee panel "Generate payment links" unticked) opts out
                            if (
                                (
                                    $appointment->isCreatePaymentLinks() === null ||
                                    !empty($appointment->isCreatePaymentLinks())
                                ) &&
                                (
                                    strpos((string)$notificationContent, '%payment_link_') !== false ||
                                    strpos((string)$notificationTranslations, '%payment_link_') !== false
                                )
                            ) {
                                $this->setPaymentLink($appointment, $bookingKey);
                            }

                            $notificationService->sendNotification(
                                $appointment->toArray(),
                                $customerNotification,
                                true,
                                $bookingKey
                            );
                        }
                    }
                }
            }
        }
    }

    /**
     * @param AbstractNotificationService $notificationService
     * @param Appointment                 $appointment
     * @param Collection                  $recurringAppointments
     * @param bool                        $logNotification
     * @param bool                        $sendInvoice
     * @param bool                        $sendIcs
     *
     * @throws InvalidArgumentException
     * @throws QueryExecutionException
     */
    public function sendRecurringNotifications(
        $notificationService,
        $appointment,
        $recurringAppointments,
        $logNotification = true,
        $sendInvoice = true,
        $sendIcs = true
    ): void {
        /** @var AbstractInvoiceApplicationService $invoiceService */
        $invoiceService = $this->container->get('application.invoice.service');

        /** @var IcsApplicationService $icsService */
        $icsService = $this->container->get('application.ics.service');

        /** @var SettingsService $settingsService */
        $settingsService = $this->container->get('domain.settings.service');

        /** @var Collection $customersRecurringAppointmentsHolders */
        $customersRecurringAppointmentsHolders = new Collection();

        $sendInvoice = $sendInvoice && $settingsService->isFeatureEnabled('invoices') && $settingsService->getSetting('notifications', 'sendInvoice');

        $placeholdersHavePaymentLink = $this->hasPaymentLinkInPlaceholders(
            $notificationService->getType(),
            'recurringPlaceholdersCustomer'
        );


        /** @var Collection $customersAppointments */
        $customersAppointments = new Collection();

        /** @var CustomerBooking $booking */
        foreach ($appointment->getBookings()->getItems() as $bookingKey => $booking) {
            if ($this->isNewBookingForNotification($booking)) {
                /** @var RecurringAppointmentsHolder $recurringAppointmentsHolder */
                $recurringAppointmentsHolder = new RecurringAppointmentsHolder();

                $recurringAppointmentsHolder->setCustomerBooking($booking);
                $recurringAppointmentsHolder->setBookingKey($bookingKey);
                $recurringAppointmentsHolder->setAppointment($appointment);
                $recurringAppointmentsHolder->setRecurringAppointments($recurringAppointments);

                $customersRecurringAppointmentsHolders->addItem(
                    $recurringAppointmentsHolder,
                    $booking->getCustomerId()->getValue()
                );

                if (!$customersAppointments->keyExists($booking->getCustomerId()->getValue())) {
                    $customersAppointments->addItem(new Collection(), $booking->getCustomerId()->getValue());
                }

                $customersAppointments->getItem($booking->getCustomerId()->getValue())->addItem(
                    $appointment
                );
            }
        }

        /** @var Appointment $recurringAppointment */
        foreach ($recurringAppointments->getItems() as $recurringAppointment) {
            /** @var CustomerBooking $booking */
            foreach ($recurringAppointment->getBookings()->getItems() as $bookingKey => $booking) {
                if ($this->isNewBookingForNotification($booking)) {
                    if ($placeholdersHavePaymentLink) {
                        $this->setPaymentLink($recurringAppointment, $bookingKey);
                    }

                    if (!$customersAppointments->keyExists($booking->getCustomerId()->getValue())) {
                        $customersAppointments->addItem(new Collection(), $booking->getCustomerId()->getValue());
                    }

                    $customersAppointments->getItem($booking->getCustomerId()->getValue())->addItem(
                        $recurringAppointment
                    );
                }
            }
        }

        /** Generate iCalendar files for all recurring appointments */
        if ($sendIcs) {
            /** @var RecurringAppointmentsHolder $customerRecurringAppointmentsHolder */
            foreach ($customersRecurringAppointmentsHolders->getItems() as $customerId => $customerRecurringAppointmentsHolder) {
                $customerRecurringAppointmentsHolder->setIcsFiles(
                    $icsService->getCustomerAppointmentsIcsCalendars(
                        $customerId,
                        $customersAppointments->getItem($customerId)
                    )
                );
            }
        }

        /** Generate invoices for all appointments */
        if ($sendInvoice) {
            /** @var RecurringAppointmentsHolder $customerRecurringAppointmentsHolder */
            foreach ($customersRecurringAppointmentsHolders->getItems() as $customerId => $customerRecurringAppointmentsHolder) {
                $paymentId = $customerRecurringAppointmentsHolder->getCustomerBooking()->getPayments() &&
                    $customerRecurringAppointmentsHolder->getCustomerBooking()->getPayments() &&
                    $customerRecurringAppointmentsHolder->getCustomerBooking()->getPayments()->keyExists(0)
                    ? $customerRecurringAppointmentsHolder->getCustomerBooking()->getPayments()->getItem(0)->getId()->getValue()
                    : null;

                if ($paymentId) {
                    $customerRecurringAppointmentsHolder->setInvoices(
                        $invoiceService->generateInvoice($paymentId)
                    );
                }
            }
        }

        /** @var Collection $customerNotifications */
        $customerNotifications = $notificationService->getByNameAndType(
            "customer_appointment_{$appointment->getStatus()->getValue()}",
            $notificationService->getType()
        );

        /** @var Notification $customerNotification */
        foreach ($customerNotifications->getItems() as $customerNotification) {
            if ($customerNotification->getStatus()->getValue() === NotificationStatus::ENABLED) {
                /** @var RecurringAppointmentsHolder $customerRecurringAppointmentsHolder */
                foreach ($customersRecurringAppointmentsHolders->getItems() as $customerId => $customerRecurringAppointmentsHolder) {
                    // set payment link for first appointment in recurring series (following are set based on placeholders in settings)
                    if ($this->addPaymentLinkToNotificationContent($customerNotification)) {
                        $this->setPaymentLink(
                            $customerRecurringAppointmentsHolder->getAppointment(),
                            $customerRecurringAppointmentsHolder->getBookingKey()
                        );
                    }

                    $data = $customerRecurringAppointmentsHolder->getAppointment()->toArray();

                    /** @var Appointment $recurringAppointment */
                    foreach ($customerRecurringAppointmentsHolder->getRecurringAppointments()->getItems() as $recurringAppointment) {
                        $data['recurring'][] = [
                            'type'                     => Entities::APPOINTMENT,
                            Entities::APPOINTMENT      => $recurringAppointment->toArray(),
                            Entities::BOOKING          => null,
                            'appointmentStatusChanged' => $recurringAppointment->isChangedStatus() && $recurringAppointment->isChangedStatus()->getValue(),
                        ];
                    }

                    $notificationService->sendNotification(
                        $data,
                        $customerNotification,
                        $logNotification,
                        $customerRecurringAppointmentsHolder->getBookingKey(),
                        null,
                        $customerRecurringAppointmentsHolder->getInvoices() ?: [],
                        $customerRecurringAppointmentsHolder->getIcsFiles() ?: []
                    );
                }
            }
        }

        /** @var Collection $providersAppointments */
        $providersAppointments = new Collection();

        /** @var Collection $providersCustomers */
        $providersCustomers = new Collection();

        $this->setProviderData($appointment, $providersAppointments, $providersCustomers);

        /** @var Appointment $recurringAppointment */
        foreach ($recurringAppointments->getItems() as $recurringAppointment) {
            $this->setProviderData($recurringAppointment, $providersAppointments, $providersCustomers);
        }

        /** @var Collection $providerNotifications */
        $providerNotifications = $notificationService->getByNameAndType(
            "provider_appointment_{$appointment->getStatus()->getValue()}",
            $notificationService->getType()
        );

        /** @var Notification $providerNotification */
        foreach ($providerNotifications->getItems() as $providerNotification) {
            if ($providerNotification->getStatus()->getValue() === NotificationStatus::ENABLED) {
                /** @var Collection $providerAppointments */
                foreach ($providersAppointments->getItems() as $providerAppointments) {
                    $data = $providerAppointments->getItem(0)->toArray();

                    /** @var Appointment $providerAppointment */
                    foreach ($providerAppointments->getItems() as $key => $providerAppointment) {
                        if ($key !== 0) {
                            $data['recurring'][] = [
                                'type'                     => Entities::APPOINTMENT,
                                Entities::APPOINTMENT      => $providerAppointment->toArray(),
                                Entities::BOOKING          => null,
                                'appointmentStatusChanged' => $providerAppointment->isChangedStatus() && $providerAppointment->isChangedStatus()->getValue(),
                            ];
                        }
                    }

                    $notificationService->sendNotification(
                        $data,
                        $providerNotification,
                        $logNotification,
                        null,
                        null,
                        null,
                        $sendIcs ? $icsService->getAppointmentsIcsCalendars(
                            $providerAppointments
                        ) : []
                    );
                }
            }
        }
    }

    /**
     * @param AbstractNotificationService $notificationService
     * @param Collection                  $appointments
     * @param bool                        $logNotification
     * @param bool                        $sendInvoice
     * @param bool                        $sendIcs
     *
     * @throws InvalidArgumentException
     * @throws QueryExecutionException
     */
    public function sendCartNotifications(
        $notificationService,
        $appointments,
        $logNotification = true,
        $sendInvoice = true,
        $sendIcs = true
    ): void {
        /** @var AbstractInvoiceApplicationService $invoiceService */
        $invoiceService = $this->container->get('application.invoice.service');

        /** @var IcsApplicationService $icsService */
        $icsService = $this->container->get('application.ics.service');

        /** @var SettingsService $settingsService */
        $settingsService = $this->container->get('domain.settings.service');

        /** @var Collection $customersCartAppointmentsHolders */
        $customersCartAppointmentsHolders = new Collection();

        $sendInvoice = $sendInvoice && $settingsService->isFeatureEnabled('invoices') && $settingsService->getSetting('notifications', 'sendInvoice');

        $placeholdersHavePaymentLink = $this->hasPaymentLinkInPlaceholders(
            $notificationService->getType(),
            'cartPlaceholdersCustomer'
        );

        /** @var Appointment $appointment */
        foreach ($appointments->getItems() as $appointment) {
            /** @var CustomerBooking $booking */
            foreach ($appointment->getBookings()->getItems() as $bookingKey => $booking) {
                if ($this->isNewBookingForNotification($booking)) {
                    if ($placeholdersHavePaymentLink) {
                        $this->setPaymentLink($appointment, $bookingKey);
                    }

                    if (!$customersCartAppointmentsHolders->keyExists($booking->getCustomerId()->getValue())) {
                        /** @var CartAppointmentsHolder $cartAppointmentsHolder */
                        $cartAppointmentsHolder = new CartAppointmentsHolder();

                        $cartAppointmentsHolder->setAppointments(new Collection());
                        $cartAppointmentsHolder->setCustomer($booking->getCustomer());

                        $customersCartAppointmentsHolders->addItem($cartAppointmentsHolder, $booking->getCustomerId()->getValue());
                    }

                    /** @var CartAppointmentsHolder $cartAppointmentsHolder */
                    $cartAppointmentsHolder = $customersCartAppointmentsHolders->getItem($booking->getCustomerId()->getValue());

                    /** @var AppointmentHolder $appointmentHolder */
                    $appointmentHolder = new AppointmentHolder();

                    $appointmentHolder->setAppointment($appointment);
                    $appointmentHolder->setBooking($booking);
                    $appointmentHolder->setBookingKey($bookingKey);

                    $cartAppointmentsHolder->getAppointments()->addItem($appointmentHolder);
                }
            }
        }


        /** Generate iCalendar files for all cart appointments */
        if ($sendIcs) {
            /** @var CartAppointmentsHolder $customerCartAppointmentsHolder */
            foreach ($customersCartAppointmentsHolders->getItems() as $customerId => $customerCartAppointmentsHolder) {
                /** @var Collection $customerAppointments */
                $customerAppointments = new Collection();

                /** @var AppointmentHolder $appointmentHolder */
                foreach ($customerCartAppointmentsHolder->getAppointments()->getItems() as $appointmentHolder) {
                    $customerAppointments->addItem($appointmentHolder->getAppointment());
                }

                $customerCartAppointmentsHolder->setIcsFiles(
                    $icsService->getCustomerAppointmentsIcsCalendars(
                        $customerId,
                        $customerAppointments
                    )
                );
            }
        }

        /** Generate invoices for all recurring appointments */
        if ($sendInvoice) {
            /** @var CartAppointmentsHolder $customerCartAppointmentsHolder */
            foreach ($customersCartAppointmentsHolders->getItems() as $customerId => $customerCartAppointmentsHolder) {
                /* @var Collection $payments */
                $payments = $customerCartAppointmentsHolder->getAppointments()->getItem(0)->getBooking()->getPayments();

                $paymentId = $payments && $payments->keyExists(0)
                    ? $payments->getItem(0)->getId()->getValue()
                    : null;

                if ($paymentId) {
                    $customerCartAppointmentsHolder->setInvoices(
                        $invoiceService->generateInvoice($paymentId)
                    );
                }
            }
        }

        /** @var Collection $customerNotifications */
        $customerNotifications = $notificationService->getByNameAndType(
            'customer_cart',
            $notificationService->getType()
        );

        /** @var Notification $customerNotification */
        foreach ($customerNotifications->getItems() as $customerNotification) {
            if ($customerNotification->getStatus()->getValue() === NotificationStatus::ENABLED) {
                /** @var CartAppointmentsHolder $customerCartAppointmentsHolder */
                foreach ($customersCartAppointmentsHolders->getItems() as $customerCartAppointmentsHolder) {
                    $data = [
                        'type'          => Entities::APPOINTMENTS,
                        'customer'      => $customerCartAppointmentsHolder->getCustomer()->toArray(),
                        'icsFiles'      => null,
                        'isRetry'       => null,
                        'status'        => 'purchase',
                        'recurring'     => [],
                        'isForCustomer' => true,
                    ];

                    foreach ($customerCartAppointmentsHolder->getAppointments()->getItems() as $appointmentHolder) {
                        $data['recurring'][] = [
                            'type'                     => Entities::APPOINTMENT,
                            Entities::APPOINTMENT      => $appointmentHolder->getAppointment()->toArray(),
                            Entities::BOOKING          => $appointmentHolder->getBooking()->toArray(),
                            'appointmentStatusChanged' =>
                                $appointmentHolder->getAppointment()->isChangedStatus() &&
                                $appointmentHolder->getAppointment()->isChangedStatus()->getValue(),
                        ];
                    }

                    $notificationService->sendNotification(
                        $data,
                        $customerNotification,
                        $logNotification,
                        null,
                        null,
                        $customerCartAppointmentsHolder->getInvoices() ?: [],
                        $customerCartAppointmentsHolder->getIcsFiles() ?: []
                    );
                }
            }
        }

        /** @var Collection $providersAppointments */
        $providersAppointments = new Collection();

        /** @var Collection $providersCustomers */
        $providersCustomers = new Collection();

        /** @var Appointment $appointment */
        foreach ($appointments->getItems() as $appointment) {
            $this->setProviderData($appointment, $providersAppointments, $providersCustomers);
        }

        /** @var Collection $providerNotifications */
        $providerNotifications = $notificationService->getByNameAndType(
            'provider_cart',
            $notificationService->getType()
        );

        /** @var Notification $providerNotification */
        foreach ($providerNotifications->getItems() as $providerNotification) {
            if ($providerNotification->getStatus()->getValue() === NotificationStatus::ENABLED) {
                /** @var Collection $providerAppointments */
                foreach ($providersAppointments->getItems() as $providerId => $providerAppointments) {
                    $recurring = [];

                    /** @var Appointment $providerAppointment */
                    foreach ($providerAppointments->getItems() as $key => $providerAppointment) {
                        $recurring[] = [
                            'type'                     => Entities::APPOINTMENT,
                            Entities::APPOINTMENT      => $providerAppointment->toArray(),
                            Entities::BOOKING          => null,
                            'appointmentStatusChanged' => $providerAppointment->isChangedStatus() && $providerAppointment->isChangedStatus()->getValue(),
                        ];
                    }

                    $notificationService->sendNotification(
                        [
                            'type'          => Entities::APPOINTMENTS,
                            'customer'      => null,
                            'customers'     => $providersCustomers->getItem($providerId)->toArray(),
                            'icsFiles'      => null,
                            'isRetry'       => null,
                            'status'        => 'purchase',
                            'recurring'     => $recurring,
                            'isForProvider' => true,
                        ],
                        $providerNotification,
                        $logNotification,
                        null,
                        null,
                        null,
                        $sendIcs ? $icsService->getAppointmentsIcsCalendars(
                            $providersAppointments->getItem($providerId)
                        ) : []
                    );
                }
            }
        }
    }

    /**
     * @param AbstractNotificationService $notificationService
     * @param Event                       $event
     * @param bool                        $logNotification
     * @param int                         $bookingKey
     *
     * @throws InvalidArgumentException
     * @throws QueryExecutionException
     */
    public function sendQrNotifications(
        $notificationService,
        $event,
        $bookingKey,
        $logNotification = true
    ): void {
        /** @var Collection $notifications */
        $notifications = $notificationService->getByNameAndType(
            "customer_event_qr_code",
            $notificationService->getType()
        );

        /** @var Notification $qrNotification */
        $qrNotification = $notifications->getItem($notifications->keys()[0]);

        if ($qrNotification->getStatus()->getValue() === NotificationStatus::ENABLED) {
            $notificationService->sendNotification(
                $event->toArray(),
                $qrNotification,
                $logNotification,
                $bookingKey
            );
        }
    }

    /**
     * Cart notifications render every booking through the cart placeholders setting,
     * so the payment link placeholder can be there instead of in the notification content.
     *
     * @param string $notificationType
     * @param string $placeholdersKey
     *
     * @return bool
     */
    private function hasPaymentLinkInPlaceholders($notificationType, $placeholdersKey): bool
    {
        /** @var SettingsService $settingsService */
        $settingsService = $this->container->get('domain.settings.service');

        $settingKey = $placeholdersKey . ($notificationType === 'email' ? '' : 'Sms');

        $settings = $settingsService->getCategorySettings('appointments');

        $contents = [
            isset($settings[$settingKey]) ? $settings[$settingKey] : null,
            isset($settings['translations'][$settingKey]) ? json_encode($settings['translations'][$settingKey]) : null,
        ];

        foreach ($contents as $content) {
            if (is_string($content) && strpos($content, '%payment_link_') !== false) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param Appointment  $appointment
     * @param int          $bookingKey
     *
     *
     * @throws InvalidArgumentException
     * @throws QueryExecutionException
     * @throws NotFoundException
     */
    private function setPaymentLink($appointment, $bookingKey): void
    {
        /** @var CustomerBooking $booking */
        $booking = $appointment->getBookings()->getItem($bookingKey);

        /** @var Payment $payment */
        $payment = $booking->getPayments() && $booking->getPayments()->keyExists(0)
            ? $booking->getPayments()->getItem(0)
            : null;

        if ($payment && $payment->getId() && !$payment->getPaymentLinks()) {
            /** @var PaymentApplicationService $paymentAS */
            $paymentAS = $this->container->get('application.payment.service');

            /** @var ServiceRepository $serviceRepository */
            $serviceRepository = $this->container->get('domain.bookable.service.repository');

            /** @var CustomerRepository $customerRepository */
            $customerRepository = $this->container->get('domain.users.customers.repository');

            /** @var Service $service */
            $service = $appointment->getService() ?: $serviceRepository->getById($appointment->getServiceId()->getValue());

            /** @var Customer $customer */
            $customer = $booking->getCustomer() ?: $customerRepository->getById($booking->getCustomerId()->getValue());

            $payment->setPaymentLinks(
                $paymentAS->createPaymentLink(
                    [
                        'type'        => Entities::APPOINTMENT,
                        'booking'     => $booking->toArray(),
                        'appointment' => $appointment->toArray(),
                        'paymentId'   => $payment->getId()->getValue(),
                        'bookable'    => $service->toArray(),
                        'customer'    => $customer->toArray(),
                    ],
                    $bookingKey
                )
            );
        }
    }

    /**
     * @param Notification $customerNotification
     *
     * @return bool
     */
    private function addPaymentLinkToNotificationContent(Notification $customerNotification): bool
    {
        return
            $customerNotification->getContent() &&
            $customerNotification->getContent()->getValue() &&
            strpos($customerNotification->getContent()->getValue(), '%payment_link_') !== false;
    }

    /**
     * Check if the booking is new and approved or pending.
     *
     * @param CustomerBooking $booking
     *
     * @return bool
     */
    private function isNewBookingForNotification(CustomerBooking $booking): bool
    {
        return
            $booking->isNew() &&
            $booking->isNew()->getValue() &&
            $booking->getCustomerId() &&
            $booking->getCustomerId()->getValue() &&
            $booking->getCustomer() &&
            (
                $booking->getStatus()->getValue() === BookingStatus::APPROVED ||
                $booking->getStatus()->getValue() === BookingStatus::PENDING
            );
    }

    /**
     * @param Appointment $appointment
     * @param Collection  $providersAppointments
     * @param Collection  $providersCustomers
     *
     * @return void
     */
    private function setProviderData(
        Appointment $appointment,
        Collection $providersAppointments,
        Collection $providersCustomers
    ): void {
        $providerId = $appointment->getProviderId()->getValue();

        /** @var Collection $appointmentCustomers */
        $appointmentCustomers = new Collection();

        /** @var CustomerBooking $booking */
        foreach ($appointment->getBookings()->getItems() as $booking) {
            if ($this->isNewBookingForNotification($booking)) {
                $appointmentCustomers->addItem($booking->getCustomer(), $booking->getCustomerId()->getValue());
            }
        }

        if (!$appointmentCustomers->length()) {
            return;
        }

        if (!$providersAppointments->keyExists($providerId)) {
            $providersAppointments->addItem(new Collection(), $providerId);
        }

        $providersAppointments->getItem($providerId)->addItem($appointment);

        if (!$providersCustomers->keyExists($providerId)) {
            $providersCustomers->addItem(new Collection(), $providerId);
        }

        /** @var Customer $customer */
        foreach ($appointmentCustomers->getItems() as $customer) {
            if (!$providersCustomers->getItem($providerId)->keyExists($customer->getId()->getValue())) {
                $providersCustomers->getItem($providerId)->addItem($customer, $customer->getId()->getValue());
            }
        }
    }
}
