<?php

/**
 * @copyright © Melograno Ventures. All rights reserved.
 * @licence   See LICENCE.md for license details.
 */

namespace AmeliaBooking\Infrastructure\WP\EventListeners\Booking\Appointment;

use AmeliaBooking\Application\Commands\CommandResult;
use AmeliaBooking\Application\Services\Bookable\AbstractPackageApplicationService;
use AmeliaBooking\Application\Services\Booking\BookingApplicationService;
use AmeliaBooking\Application\Services\Booking\IcsApplicationService;
use AmeliaBooking\Application\Services\Helper\HelperService;
use AmeliaBooking\Application\Services\Integration\ApplicationIntegrationService;
use AmeliaBooking\Application\Services\Invoice\AbstractInvoiceApplicationService;
use AmeliaBooking\Application\Services\Mobile\PushNotificationService;
use AmeliaBooking\Application\Services\Notification\ApplicationNotificationService;
use AmeliaBooking\Application\Services\Notification\EmailNotificationService;
use AmeliaBooking\Application\Services\Notification\SMSNotificationService;
use AmeliaBooking\Application\Services\Notification\AbstractWhatsAppNotificationService;
use AmeliaBooking\Application\Services\Payment\InvoiceApplicationService;
use AmeliaBooking\Application\Services\Payment\PaymentApplicationService;
use AmeliaBooking\Application\Services\WebHook\AbstractWebHookApplicationService;
use AmeliaBooking\Domain\Common\Exceptions\InvalidArgumentException;
use AmeliaBooking\Domain\Entity\Bookable\Service\Package;
use AmeliaBooking\Domain\Entity\Booking\Appointment\Appointment;
use AmeliaBooking\Domain\Entity\Booking\Appointment\CustomerBooking;
use AmeliaBooking\Domain\Entity\Booking\Event\Event;
use AmeliaBooking\Domain\Entity\Entities;
use AmeliaBooking\Domain\Entity\User\Customer;
use AmeliaBooking\Domain\Factory\Booking\Appointment\AppointmentFactory;
use AmeliaBooking\Domain\Factory\Booking\Event\EventFactory;
use AmeliaBooking\Domain\Services\Mobile\MobileNotificationPreferences;
use AmeliaBooking\Domain\Services\Settings\SettingsService;
use AmeliaBooking\Domain\ValueObjects\BooleanValueObject;
use AmeliaBooking\Domain\ValueObjects\String\BookingStatus;
use AmeliaBooking\Infrastructure\Common\Container;
use AmeliaBooking\Infrastructure\Common\Exceptions\NotFoundException;
use AmeliaBooking\Infrastructure\Common\Exceptions\QueryExecutionException;
use AmeliaBooking\Infrastructure\Repository\Bookable\Service\PackageRepository;
use AmeliaBooking\Infrastructure\Repository\Booking\Appointment\CustomerBookingRepository;
use AmeliaBooking\Infrastructure\Repository\Coupon\CouponRepository;
use AmeliaBooking\Infrastructure\Repository\Payment\PaymentRepository;
use Exception;
use Interop\Container\Exception\ContainerException;
use Slim\Exception\ContainerValueNotFoundException;

/**
 * Class BookingAddedEventHandler
 *
 * @package AmeliaBooking\Infrastructure\WP\EventListeners\Booking\Appointment
 */
class BookingAddedEventHandler
{
    /** @var string */
    public const BOOKING_ADDED = 'bookingAdded';

    /** @var string */
    public const PACKAGE_PURCHASED = 'packagePurchased';

    /**
     * @param CommandResult $commandResult
     * @param Container     $container
     *
     * @throws NotFoundException
     * @throws InvalidArgumentException
     * @throws ContainerValueNotFoundException
     * @throws QueryExecutionException
     * @throws ContainerException
     * @throws Exception
     */
    public static function handle($commandResult, $container): void
    {
        /** @var ApplicationIntegrationService $applicationIntegrationService */
        $applicationIntegrationService = $container->get('application.integration.service');
        /** @var EmailNotificationService $emailNotificationService */
        $emailNotificationService = $container->get('application.emailNotification.service');
        /** @var SMSNotificationService $smsNotificationService */
        $smsNotificationService = $container->get('application.smsNotification.service');
        /** @var AbstractWhatsAppNotificationService $whatsAppNotificationService */
        $whatsAppNotificationService = $container->get('application.whatsAppNotification.service');
        /** @var ApplicationNotificationService $applicationNotificationService */
        $applicationNotificationService = $container->get('application.notification.service');
        /** @var PushNotificationService $pushNotificationService */
        $pushNotificationService = $container->get('application.mobile.pushNotification.service');
        /** @var SettingsService $settingsService */
        $settingsService = $container->get('domain.settings.service');
        /** @var AbstractWebHookApplicationService $webHookService */
        $webHookService = $container->get('application.webHook.service');
        /** @var BookingApplicationService $bookingApplicationService */
        $bookingApplicationService = $container->get('application.booking.booking.service');
        /** @var PaymentRepository $paymentRepository */
        $paymentRepository = $container->get('domain.payment.repository');
        /** @var CustomerBookingRepository $bookingRepository */
        $bookingRepository = $container->get('domain.booking.customerBooking.repository');
        /** @var PaymentApplicationService $paymentAS */
        $paymentAS = $container->get('application.payment.service');
        /** @var AbstractPackageApplicationService $packageApplicationService */
        $packageApplicationService = $container->get('application.bookable.package');
        /** @var AbstractInvoiceApplicationService $invoiceService */
        $invoiceService = $container->get('application.invoice.service');

        $type = $commandResult->getData()['type'];

        $booking = $commandResult->getData()[Entities::BOOKING];
        $appointmentStatusChanged = $commandResult->getData()['appointmentStatusChanged'];

        $paymentId = $commandResult->getData()['paymentId'];

        $invoice = null;
        if (
            $paymentId &&
            $settingsService->isFeatureEnabled('invoices') &&
            $settingsService->getSetting('notifications', 'sendInvoice') &&
            (empty($booking) || $booking['status'] !== BookingStatus::WAITING)
        ) {
            $invoice = $invoiceService->generateInvoice($paymentId);
        }

        if (!empty($booking['couponId']) && empty($booking['coupon'])) {
            /** @var CouponRepository $couponRepository */
            $couponRepository = $container->get('domain.coupon.repository');
            try {
                $coupon = $couponRepository->getById($booking['couponId']);
                $booking['coupon'] = $coupon->toArray();
                unset($booking['coupon']['serviceList']);
                unset($booking['coupon']['eventList']);
                unset($booking['coupon']['packageList']);
            } catch (NotFoundException $e) {
            }
        }

        $recurringData = $commandResult->getData()['recurring'];

        if ($commandResult->getData()['packageId']) {
            /** @var PackageRepository $packageRepository */
            $packageRepository = $container->get('domain.bookable.package.repository');

            /** @var Package $package */
            $package = $packageRepository->getById($commandResult->getData()['packageId']);

            $packageReservation = array_merge(
                array_merge($package->toArray(), ['customer' => $commandResult->getData()['customer']]),
                [
                    'status'            => 'purchased',
                    'packageCustomerId' => !empty($commandResult->getData()['packageCustomerId']) ?
                        $commandResult->getData()['packageCustomerId'] : null,
                    'isRetry'           => !empty($commandResult->getData()['isRetry']) ?
                        $commandResult->getData()['isRetry'] : null,
                    'recurring'         => []
                ]
            );

            if (!empty($paymentId) && empty($commandResult->getData()['fromLink'])) {
                $data            = $commandResult->getData();
                $data['booking'] = $booking;
                $data['type']    = Entities::PACKAGE;
                $data['package'] = $package->toArray();
                $data['bookable']            = $package->toArray();
                $data['packageReservations'] = $booking === null ? [] : array_merge([$data['appointment']], array_column($data['recurring'], 'appointment'));
                $packageReservation['paymentLinks'] = $paymentAS->createPaymentLink($data);
            }

            if ($booking === null) {
                $packageReservation['onlyOneEmployee'] = $packageApplicationService->getOnlyOneEmployee($package->toArray());
                $emailNotificationService->sendPackageNotifications($packageReservation, true, true, $invoice);

                if ($settingsService->getSetting('notifications', 'smsSignedIn') === true) {
                    $smsNotificationService->sendPackageNotifications($packageReservation, true);
                }

                if ($whatsAppNotificationService->checkRequiredFields()) {
                    $whatsAppNotificationService->sendPackageNotifications($packageReservation, true);
                }

                /** @var HelperService $helperService */
                $helperService = $container->get('application.helper.service');

                $packageReservation['customer']['customerPanelUrl'] = $helperService->getCustomerCabinetUrl(
                    $packageReservation['customer']['email'],
                    'email',
                    null,
                    null,
                    '',
                    false,
                    !empty($packageReservation['customer']['id']) ? (int)$packageReservation['customer']['id'] : null
                );

                $webHookService->process(self::PACKAGE_PURCHASED, $packageReservation, null);

                if (!empty($paymentId)) {
                    $paymentRepository->updateFieldById($paymentId, 1, 'actionsCompleted');
                }

                return;
            }
        }

        $booking['isLastBooking'] = true;

        /** @var Appointment|Event|null $reservationObject */
        $reservationObject = null;

        if ($type === Entities::APPOINTMENT) {
            $reservationObject = AppointmentFactory::create($commandResult->getData()[$type]);
        }

        if ($type === Entities::EVENT) {
            $reservationObject = EventFactory::create($commandResult->getData()[$type]);
        }

        $reservation = $reservationObject->toArray();


        $reservation['isRetry'] = !empty($commandResult->getData()['isRetry']) ?
            $commandResult->getData()['isRetry'] : false;

        $data            = $commandResult->getData();
        $data['booking'] = $booking;
        if ($type === Entities::APPOINTMENT) {
            $bookingApplicationService->setReservationEntities($reservationObject);
            $data['bookable'] = $reservationObject->getService()->toArray();
        } else {
            $data['bookable'] = $reservationObject->toArray();
        }

        foreach ($reservation['bookings'] as $index => $reservationBooking) {
            if ($booking['id'] === $reservationBooking['id']) {
                $reservation['bookings'][$index]['isLastBooking'] = true;
                $reservationObject->getBookings()->getItem($index)->setLastBooking(new BooleanValueObject(true));

                if (empty($reservationBooking['customer']) && !empty($commandResult->getData()['customer'])) {
                    $reservation['bookings'][$index]['customer'] = $commandResult->getData()['customer'];
                }

                if (!empty($paymentId) && !$commandResult->getData()['packageId'] && empty($commandResult->getData()['fromLink'])) {
                    $reservation['bookings'][$index]['payments'][0]['paymentLinks'] = $paymentAS->createPaymentLink($data, $index);
                }
            }
        }


        if ($type === Entities::APPOINTMENT) {
            $reservation['provider'] = $reservationObject->getProvider()->toArray();

            $applicationIntegrationService->handleAppointment(
                $reservationObject,
                $reservation,
                ApplicationIntegrationService::BOOKING_ADDED
            );
        }

        if ($type === Entities::EVENT) {
            $applicationIntegrationService->handleEvent(
                $reservationObject,
                $reservationObject->getPeriods(),
                $reservation,
                ApplicationIntegrationService::BOOKING_ADDED,
                [
                    ApplicationIntegrationService::SKIP_LESSON_SPACE => true,
                ]
            );
        }

        foreach ($recurringData as $key => $recurringReservationData) {
            $recurringReservationObject = AppointmentFactory::create($recurringReservationData[$type]);

            $bookingApplicationService->setReservationEntities($recurringReservationObject);

            /** @var CustomerBooking $recurringBooking */
            foreach ($recurringReservationObject->getBookings()->getItems() as $recurringBooking) {
                foreach ($recurringData[$key][$type]['bookings'] as $recurringBookingKey => $recurringBookingData) {
                    if (
                        $recurringBooking->getCustomer() &&
                        $recurringBooking->getCustomer()->getId()->getValue() === $recurringBookingData['customerId']
                    ) {
                        $recurringData[$key][$type]['bookings'][$recurringBookingKey]['customer'] = $recurringBooking->getCustomer()->toArray();
                    }
                }
            }

            $recurringData[$key][$type]['provider'] = $recurringReservationObject->getProvider()->toArray();

            $applicationIntegrationService->handleAppointment(
                $recurringReservationObject,
                $recurringData[$key][$type],
                ApplicationIntegrationService::BOOKING_ADDED
            );

            $currentBookingIndex = 0;

            foreach ($recurringReservationData[$type]['bookings'] as $index => $reservationBooking) {
                $recurringData[$key][$type]['bookings'][$index]['isLastBooking'] = true;

                if ($recurringReservationData['booking']['id'] === $reservationBooking['id']) {
                    $currentBookingIndex = $index;
                }
            }

            if (!$commandResult->getData()['packageId'] && empty($commandResult->getData()['fromLink'])) {
                $dataRecurring = $recurringReservationData;
                $dataRecurring['bookable']  = $recurringReservationObject->toArray()['service'];
                $dataRecurring['customer']  = $data['customer'];
                $dataRecurring['recurring'] = array_column($recurringData, 'appointment');
                $recurringData[$key][$type]['bookings'][$currentBookingIndex]['payments'][0]['paymentLinks'] =
                    $paymentAS->createPaymentLink($dataRecurring, $currentBookingIndex, $key);
            }
        }

        /** @var IcsApplicationService $icsService */
        $icsService = $container->get('application.ics.service');

        $recurringBookingIds = [];

        $icsFiles = [];

        foreach ($recurringData as $recurringReservation) {
            if ((int)$recurringReservation[Entities::BOOKING]['customerId'] === (int)$booking['customerId']) {
                $recurringBookingIds[] = $recurringReservation[Entities::BOOKING]['id'];
            }
        }

        $bookingKey = null;

        foreach ($reservation['bookings'] as $index => $reservationBooking) {
            if (
                $reservationBooking['id'] === $booking['id'] &&
                ($booking['status'] === BookingStatus::APPROVED || $booking['status'] === BookingStatus::PENDING)
            ) {
                $icsFiles = $icsService->getIcsData(
                    $type,
                    $booking['id'],
                    $recurringBookingIds,
                    true
                );

                $reservation['bookings'][$index]['icsFiles'] = $icsFiles;

                $bookingKey = $index;
            }
        }

        $reservation['recurring'] = $recurringData;

        if (
            $appointmentStatusChanged === true &&
            !$commandResult->getData()['packageId'] &&
            !$commandResult->getData()['isCart']
        ) {
            foreach ($reservation['bookings'] as $bookingKey => $bookingArray) {
                if (
                    $bookingArray['id'] !== $booking['id'] &&
                    $bookingArray['status'] === BookingStatus::APPROVED &&
                    $reservation['status'] === BookingStatus::APPROVED
                ) {
                    $reservation['bookings'][$bookingKey]['isChangedStatus'] = true;

                    /** @var Customer $customer */
                    $customer = $reservationObject->getBookings()->keyExists($bookingKey)
                        ? $reservationObject->getBookings()->getItem($bookingKey)->getCustomer()
                        : null;

                    if (
                        empty($commandResult->getData()['fromLink']) &&
                        !empty($reservation['bookings'][$bookingKey]['payments'][0]) &&
                        $customer
                    ) {
                        $reservation['bookings'][$bookingKey]['payments'][0]['paymentLinks'] =
                            $paymentAS->createPaymentLink(
                                array_merge(
                                    $data,
                                    [
                                        'paymentId' => $reservation['bookings'][$bookingKey]['payments'][0]['id'],
                                        'booking'   => $reservation['bookings'][$bookingKey],
                                        'customer'  => $customer->toArray(),
                                        'bookable'  => $reservationObject->getService()->toArray(),
                                    ]
                                ),
                                $bookingKey
                            );
                    }
                }
            }
        }

        // what the status notifications get, so their per-booking choices stay out of the webhook data
        $statusReservation = $reservation;

        if (!empty($commandResult->getData()['packageBookingFromBackend'])) {
            $booking['packageBookingFromBackend'] = $commandResult->getData()['packageBookingFromBackend'];

            // "Notify the customer(s)" of a package booking made from the admin panel decides for this
            // customer only: the appointment it was added to keeps its own setting for everyone else
            $booking['notifyCustomer'] = $commandResult->getData()['notifyCustomer'] ?? null;

            // the status notifications notify customers by the appointment's notifyParticipants alone
            if ($appointmentStatusChanged === true && $booking['notifyCustomer'] !== null) {
                $appointmentNotifies = !empty($reservation['notifyParticipants']);

                $statusReservation['notifyParticipants'] = $appointmentNotifies || $booking['notifyCustomer'];

                foreach ($statusReservation['bookings'] as $index => $reservationBooking) {
                    $notify = $reservationBooking['id'] === $booking['id']
                        ? $booking['notifyCustomer']
                        : $appointmentNotifies;

                    if (!$notify) {
                        $statusReservation['bookings'][$index]['skipNotification'] = true;
                    }
                }
            }
        }

        if (
            $appointmentStatusChanged === true &&
            !$commandResult->getData()['packageId'] &&
            !$commandResult->getData()['isCart']
        ) {
            $emailNotificationService->sendAppointmentStatusNotifications(
                $statusReservation,
                empty($commandResult->getData()['fromLink']),
                true,
                false,
                !empty($invoice)
            );

            if ($settingsService->getSetting('notifications', 'smsSignedIn') === true) {
                $smsNotificationService->sendAppointmentStatusNotifications($statusReservation, empty($commandResult->getData()['fromLink']), true);
            }

            if ($whatsAppNotificationService->checkRequiredFields()) {
                $whatsAppNotificationService->sendAppointmentStatusNotifications($statusReservation, empty($commandResult->getData()['fromLink']), true);
            }

            $pushNotificationService->sendFromArray(
                $reservation,
                MobileNotificationPreferences::CATEGORY_NEW_BOOKINGS,
                $booking
            );
        }

        if (
            $settingsService->isFeatureEnabled('eTickets') &&
            $appointmentStatusChanged !== true &&
            $type === Entities::EVENT &&
            !empty($booking['payments'][0]) &&
            ($booking['payments'][0]['status'] === 'paid' || $booking['payments'][0]['gateway'] === 'onSite')
        ) {
            $applicationNotificationService->sendEventQrNotification($reservationObject, $bookingKey);
        }

        if (
            $appointmentStatusChanged !== true &&
            !$commandResult->getData()['packageId'] &&
            !$commandResult->getData()['isCart']
        ) {
            $emailNotificationService->sendBookingAddedNotifications($reservation, $booking, true, $invoice);

            if ($settingsService->getSetting('notifications', 'smsSignedIn') === true) {
                $smsNotificationService->sendBookingAddedNotifications($reservation, $booking, true);
            }

            if ($whatsAppNotificationService->checkRequiredFields()) {
                $whatsAppNotificationService->sendBookingAddedNotifications($reservation, $booking, true);
            }

            $pushNotificationService->sendFromArray(
                $reservation,
                MobileNotificationPreferences::CATEGORY_NEW_BOOKINGS,
                $booking
            );
        }

        if ($commandResult->getData()['packageId']) {
            $packageReservation = array_merge(
                $packageReservation,
                [
                    'icsFiles'          => $icsFiles,
                    'recurring' => array_merge(
                        [
                            [
                                'type'                     => Entities::APPOINTMENT,
                                Entities::APPOINTMENT      => $reservation,
                                Entities::BOOKING          => $booking,
                                'appointmentStatusChanged' => $appointmentStatusChanged,
                            ]
                        ],
                        $reservation['recurring']
                    )
                ]
            );

            $emailNotificationService->sendPackageNotifications($packageReservation, true, true, $invoice);

            if ($settingsService->getSetting('notifications', 'smsSignedIn') === true) {
                $smsNotificationService->sendPackageNotifications($packageReservation, true);
            }

            if ($whatsAppNotificationService->checkRequiredFields()) {
                $whatsAppNotificationService->sendPackageNotifications($packageReservation, true);
            }
        }

        if ($commandResult->getData()['isCart']) {
            // The cart email has no single status to gate ICS files on, so attach only the bookings whose
            // own status and appointment status are enabled in the ICS settings, the way the backend cart does.
            // A group appointment below its minimum capacity stays pending while its bookings are approved.
            $icsStatuses = $icsService->getIcsStatuses();

            $cartIcsBookingIds = [];

            $cartItems = array_merge(
                [[$type => $reservation, Entities::BOOKING => $booking]],
                $reservation['recurring']
            );

            foreach ($cartItems as $cartItem) {
                if (
                    in_array($cartItem[$type]['status'], $icsStatuses, true) &&
                    in_array($cartItem[Entities::BOOKING]['status'], $icsStatuses, true)
                ) {
                    $cartIcsBookingIds[] = $cartItem[Entities::BOOKING]['id'];
                }
            }

            $cartReservation = [
                'type'              => Entities::APPOINTMENTS,
                'customer'          => $commandResult->getData()['customer'],
                'icsFiles'          => $cartIcsBookingIds ? $icsService->getIcsData(
                    $type,
                    array_shift($cartIcsBookingIds),
                    $cartIcsBookingIds,
                    true
                ) : [],
                'isRetry'           => !empty($commandResult->getData()['isRetry']) ?
                    $commandResult->getData()['isRetry'] : null,
                'status'            => 'purchase',
                'recurring' => array_merge(
                    [
                        [
                            'type'                     => Entities::APPOINTMENT,
                            Entities::APPOINTMENT      => $reservation,
                            Entities::BOOKING          => $booking,
                            'appointmentStatusChanged' => $appointmentStatusChanged,
                        ]
                    ],
                    $reservation['recurring']
                )
            ];

            $emailNotificationService->sendCartNotifications($cartReservation, true, true, $invoice);

            if ($settingsService->getSetting('notifications', 'smsSignedIn') === true) {
                $smsNotificationService->sendCartNotifications($cartReservation, true);
            }

            if ($whatsAppNotificationService->checkRequiredFields()) {
                $whatsAppNotificationService->sendCartNotifications($cartReservation, true);
            }
        }

        foreach ($recurringData as $key => $recurringReservationData) {
            if ($recurringReservationData['appointmentStatusChanged'] === true) {
                foreach ($recurringReservationData[$type]['bookings'] as $bookingKey => $recurringReservationBooking) {
                    if ($recurringReservationBooking['customerId'] === $booking['customerId']) {
                        $recurringData[$key][$type]['bookings'][$bookingKey]['skipNotification'] = true;
                    }

                    if (
                        $recurringReservationBooking['id'] !== $booking['id'] &&
                        $recurringReservationBooking['status'] === BookingStatus::APPROVED &&
                        $recurringData[$key][$type]['status'] === BookingStatus::APPROVED
                    ) {
                        $recurringData[$key][$type]['bookings'][$bookingKey]['isChangedStatus'] = true;

                        if (
                            empty($commandResult->getData()['fromLink']) &&
                            !empty($recurringData[$key][$type]['bookings'][$bookingKey]['payments'][0]) &&
                            $recurringData[$key][$type]['bookings'][$bookingKey]['customer']
                        ) {
                            $recurringData[$key][$type]['bookings'][$bookingKey]['payments'][0]['paymentLinks'] =
                                $paymentAS->createPaymentLink(
                                    array_merge(
                                        $data,
                                        [
                                            'paymentId' => $recurringData[$key][$type]['bookings'][$bookingKey]['payments'][0]['id'],
                                            'booking'   => $recurringData[$key][$type]['bookings'][$bookingKey],
                                            'customer'  => $recurringData[$key][$type]['bookings'][$bookingKey]['customer'],
                                            'bookable'  => $reservationObject->getService()->toArray(),
                                        ]
                                    ),
                                    $bookingKey
                                );
                        }
                    }
                }

                $notifyProvider =
                    $recurringReservationData[$type]['providerId'] !== $reservation['providerId'] &&
                    !$commandResult->getData()['isCart'] &&
                    !$commandResult->getData()['packageId'];

                $emailNotificationService->sendAppointmentStatusNotifications(
                    $recurringData[$key][$type],
                    true,
                    true,
                    false,
                    !empty($invoice),
                    $notifyProvider
                );

                if ($settingsService->getSetting('notifications', 'smsSignedIn') === true) {
                    $smsNotificationService->sendAppointmentStatusNotifications(
                        $recurringData[$key][$type],
                        true,
                        true,
                        false,
                        false,
                        $notifyProvider
                    );
                }

                if ($whatsAppNotificationService->checkRequiredFields()) {
                    $whatsAppNotificationService->sendAppointmentStatusNotifications(
                        $recurringData[$key][$type],
                        true,
                        true,
                        false,
                        false,
                        $notifyProvider
                    );
                }

                $pushNotificationService->sendFromArray(
                    $recurringData[$key][$type],
                    MobileNotificationPreferences::CATEGORY_NEW_BOOKINGS,
                    $recurringReservationData['booking'] ?? null
                );
            }
        }

        $webHookService->process(
            self::BOOKING_ADDED,
            $reservation,
            [
                array_merge(
                    $booking,
                    [
                        'isRecurringBooking'   => $recurringData && !$commandResult->getData()['packageId'],
                        'isPackageBooking'     => !!$commandResult->getData()['packageId'],
                        'isPackageAppointment' => !!$commandResult->getData()['isPackageAppointment'],
                    ]
                )
            ]
        );

        foreach ($recurringData as $recurringReservationData) {
            $webHookService->process(
                self::BOOKING_ADDED,
                $recurringReservationData[$type],
                [
                    array_merge(
                        $recurringReservationData['booking'],
                        [
                            'isRecurringBooking' => !$commandResult->getData()['packageId'],
                            'isPackageBooking'   => !!$commandResult->getData()['packageId'],
                        ]
                    )
                ]
            );

            $bookingRepository->updateFieldById($recurringReservationData['booking']['id'], 1, 'actionsCompleted');
        }

        if (!empty($commandResult->getData()['paymentId'])) {
            $paymentRepository->updateFieldById($commandResult->getData()['paymentId'], 1, 'actionsCompleted');
        }

        if (!empty($booking['id'])) {
            $bookingRepository->updateFieldById($booking['id'], 1, 'actionsCompleted');
        }
    }
}
