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
use AmeliaBooking\Domain\Entity\Booking\Appointment\CustomerBooking;
use AmeliaBooking\Domain\Entity\Booking\Event\Event;
use AmeliaBooking\Domain\Entity\Entities;
use AmeliaBooking\Domain\Entity\Notification\Notification;
use AmeliaBooking\Domain\Entity\Payment\Payment;
use AmeliaBooking\Domain\Entity\User\Customer;
use AmeliaBooking\Domain\Services\Settings\SettingsService;
use AmeliaBooking\Domain\ValueObjects\String\BookingStatus;
use AmeliaBooking\Domain\ValueObjects\String\NotificationStatus;
use AmeliaBooking\Infrastructure\Common\Container;
use AmeliaBooking\Infrastructure\Common\Exceptions\NotFoundException;
use AmeliaBooking\Infrastructure\Common\Exceptions\QueryExecutionException;
use AmeliaBooking\Infrastructure\Repository\User\CustomerRepository;

/**
 * Class EventNotificationService
 *
 * @package AmeliaBooking\Application\Services\Notification
 */
class EventNotificationService
{
    /** @var Container */
    protected $container;

    /**
     * EventNotificationService constructor.
     *
     * @param Container $container
     */
    public function __construct(Container $container)
    {
        $this->container = $container;
    }

    /**
     * @param AbstractNotificationService $notificationService
     * @param Event                       $event
     * @param CustomerBooking             $booking
     * @param bool                        $logNotification
     *
     * @throws InvalidArgumentException
     * @throws QueryExecutionException
     */
    public function sendProviderEventBookingCancelledNotifications(
        $notificationService,
        $event,
        $booking,
        $logNotification = true
    ): void {
        $eventArray = $event->toArray();

        $eventArray['bookings'] = [$booking->toArray()];

        /** @var Collection $providerNotifications */
        $providerNotifications = $notificationService->getByNameAndType(
            'provider_event_canceled',
            $notificationService->getType()
        );

        $sendDefault = $notificationService->sendDefault($providerNotifications, $eventArray);

        /** @var Notification $providerNotification */
        foreach ($providerNotifications->getItems() as $providerNotification) {
            if (
                $providerNotification->getStatus()->getValue() === NotificationStatus::ENABLED &&
                $notificationService->checkCustom($providerNotification, $eventArray, $sendDefault)
            ) {
                $notificationService->sendNotification(
                    $eventArray,
                    $providerNotification,
                    $logNotification
                );
            }
        }
    }

    /**
     * @param AbstractNotificationService $notificationService
     * @param Event                       $event
     * @param CustomerBooking             $booking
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
        $event,
        $booking,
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

        $bookingKey = null;

        /** @var CustomerBooking $eventBooking */
        foreach ($event->getBookings()->getItems() as $eventBookingKey => $eventBooking) {
            if ($eventBooking->getId()->getValue() === $booking->getId()->getValue()) {
                $bookingKey = $eventBookingKey;

                break;
            }
        }

        if ($bookingKey === null) {
            return;
        }

        /** @var Collection $statusNotifications */
        $statusNotifications = new Collection();

        $sendInvoice = $sendInvoice && $settingsService->isFeatureEnabled('invoices') && $settingsService->getSetting('notifications', 'sendInvoice');

        if (
            (
                !$booking->getSkipNotification() ||
                !$booking->getSkipNotification()->getValue()
            ) &&
            $booking->isChangedStatus() &&
            $booking->isChangedStatus()->getValue()
        ) {
            $notificationStatus = $booking->getStatus()->getValue();

            if (!$statusNotifications->keyExists($notificationStatus)) {
                $statusNotifications->addItem(
                    $notificationService->getByNameAndType(
                        "customer_event_{$notificationStatus}",
                        $notificationService->getType()
                    ),
                    $notificationStatus
                );
            }

            /** @var Collection $customerNotifications */
            $customerNotifications = $statusNotifications->getItem($notificationStatus);

            $sendDefault = $notificationService->sendDefault($customerNotifications, $event->toArray());

            /** @var Notification $customerNotification */
            foreach ($customerNotifications->getItems() as $customerNotification) {
                if (
                    $customerNotification->getStatus()->getValue() === NotificationStatus::ENABLED &&
                    $notificationService->checkCustom(
                        $customerNotification,
                        $event->toArray(),
                        $sendDefault
                    ) && $notifyCustomers
                ) {
                    if (
                        $customerNotification->getContent() &&
                        $customerNotification->getContent()->getValue() &&
                        strpos($customerNotification->getContent()->getValue(), '%payment_link_') !== false
                    ) {
                        $this->setPaymentLink($event, $bookingKey);
                    }

                    if ($sendIcs) {
                        $booking->setIcsFiles(
                            $icsService->getCustomerEventIcsCalendars($event, $booking->getCustomerId()->getValue())
                        );
                    }

                    $notificationService->sendNotification(
                        array_merge(
                            $event->toArray(),
                            [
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

    /**
     * @param AbstractNotificationService $notificationService
     * @param Event                       $event
     *
     * @throws QueryExecutionException
     * @throws InvalidArgumentException
     */
    public function sendEventUpdatedNotifications(
        $notificationService,
        $event
    ): void {
        // Notify customers
        /** @var Collection $customerNotifications */
        $customerNotifications = $notificationService->getByNameAndType(
            'customer_event_updated',
            $notificationService->getType()
        );

        $sendDefault = $notificationService->sendDefault($customerNotifications, $event->toArray());

        /** @var Notification $customerNotification */
        foreach ($customerNotifications->getItems() as $customerNotification) {
            if (
                $customerNotification->getStatus()->getValue() === NotificationStatus::ENABLED &&
                $notificationService->checkCustom(
                    $customerNotification,
                    $event->toArray(),
                    $sendDefault
                )
            ) {
                /** @var CustomerBooking $booking */
                foreach ($event->getBookings()->getItems() as $bookingKey => $booking) {
                    if (
                        $booking->getStatus()->getValue() === BookingStatus::APPROVED &&
                        $event->getStatus()->getValue() === BookingStatus::APPROVED
                    ) {
                        $notificationService->sendNotification(
                            $event->toArray(),
                            $customerNotification,
                            true,
                            $bookingKey
                        );
                    }
                }
            }
        }

        if ($event->getStatus()->getValue() === BookingStatus::APPROVED) {
            /** @var Collection $providerNotifications */
            $providerNotifications = $notificationService->getByNameAndType(
                'provider_event_updated',
                $notificationService->getType()
            );

            $sendDefault = $notificationService->sendDefault($providerNotifications, $event->toArray());

            /** @var Notification $providerNotification */
            foreach ($providerNotifications->getItems() as $providerNotification) {
                if (
                    $providerNotification->getStatus()->getValue() === NotificationStatus::ENABLED &&
                    $notificationService->checkCustom(
                        $providerNotification,
                        $event->toArray(),
                        $sendDefault
                    )
                ) {
                    $notificationService->sendNotification(
                        $event->toArray(),
                        $providerNotification,
                        true
                    );
                }
            }
        }
    }

    /**
     * @param Event $event
     * @param int   $bookingKey
     *
     *
     * @throws InvalidArgumentException
     * @throws QueryExecutionException
     * @throws NotFoundException
     */
    private function setPaymentLink($event, $bookingKey): void
    {
        /** @var CustomerBooking $booking */
        $booking = $event->getBookings()->getItem($bookingKey);

        /** @var Payment $payment */
        $payment = $booking->getPayments() && $booking->getPayments()->keyExists(0)
            ? $booking->getPayments()->getItem(0)
            : null;

        if ($payment && $payment->getId() && !$payment->getPaymentLinks()) {
            /** @var PaymentApplicationService $paymentAS */
            $paymentAS = $this->container->get('application.payment.service');

            /** @var CustomerRepository $customerRepository */
            $customerRepository = $this->container->get('domain.users.customers.repository');

            /** @var Customer $customer */
            $customer = $booking->getCustomer() ?: $customerRepository->getById($booking->getCustomerId()->getValue());

            $payment->setPaymentLinks(
                $paymentAS->createPaymentLink(
                    [
                        'type'      => Entities::EVENT,
                        'booking'   => $booking->toArray(),
                        'event'     => $event->toArray(),
                        'paymentId' => $payment->getId()->getValue(),
                        'bookable'  => $event->toArray(),
                        'customer'  => $customer->toArray(),
                    ],
                    $bookingKey
                )
            );
        }
    }
}
