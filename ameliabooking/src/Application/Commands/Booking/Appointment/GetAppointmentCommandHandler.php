<?php

namespace AmeliaBooking\Application\Commands\Booking\Appointment;

use AmeliaBooking\Application\Commands\CommandHandler;
use AmeliaBooking\Application\Commands\CommandResult;
use AmeliaBooking\Application\Common\Exceptions\AccessDeniedException;
use AmeliaBooking\Application\Services\Booking\AppointmentApplicationService;
use AmeliaBooking\Application\Services\CustomField\AbstractCustomFieldApplicationService;
use AmeliaBooking\Application\Services\Payment\PaymentApplicationService;
use AmeliaBooking\Application\Services\Reservation\AppointmentReservationService;
use AmeliaBooking\Application\Services\Tag\TagApplicationService;
use AmeliaBooking\Application\Services\User\CustomerApplicationService;
use AmeliaBooking\Application\Services\User\ProviderApplicationService;
use AmeliaBooking\Application\Services\User\SensitiveDataService;
use AmeliaBooking\Application\Services\User\UserApplicationService;
use AmeliaBooking\Domain\Collection\Collection;
use AmeliaBooking\Domain\Common\Exceptions\InvalidArgumentException;
use AmeliaBooking\Domain\Factory\Booking\Appointment\CustomerBookingFactory;
use AmeliaBooking\Domain\Entity\Booking\Appointment\Appointment;
use AmeliaBooking\Domain\Entity\Booking\Appointment\CustomerBooking;
use AmeliaBooking\Domain\Entity\Bookable\Service\PackageCustomer;
use AmeliaBooking\Domain\Entity\Bookable\Service\PackageCustomerService;
use AmeliaBooking\Domain\Entity\Entities;
use AmeliaBooking\Domain\Entity\Payment\Payment;
use AmeliaBooking\Domain\Entity\User\AbstractUser;
use AmeliaBooking\Domain\Services\Settings\SettingsService;
use AmeliaBooking\Infrastructure\Common\Exceptions\NotFoundException;
use AmeliaBooking\Infrastructure\Common\Exceptions\QueryExecutionException;
use AmeliaBooking\Infrastructure\Repository\Bookable\Service\ServiceRepository;
use AmeliaBooking\Infrastructure\Repository\Booking\Appointment\AppointmentRepository;
use AmeliaBooking\Infrastructure\Repository\Bookable\Service\PackageCustomerServiceRepository;
use AmeliaBooking\Infrastructure\Repository\CustomField\CustomFieldRepository;
use AmeliaBooking\Infrastructure\Repository\Payment\PaymentRepository;
use AmeliaBooking\Infrastructure\Services\LessonSpace\AbstractLessonSpaceService;
use AmeliaBooking\Infrastructure\WP\Integrations\IvyForms\IvyFormsService;
use DateTimeZone;

/**
 * Class GetAppointmentCommandHandler
 *
 * @package AmeliaBooking\Application\Commands\Booking\Appointment
 */
class GetAppointmentCommandHandler extends CommandHandler
{
    /**
     * @param GetAppointmentCommand $command
     *
     * @return CommandResult
     * @throws AccessDeniedException
     * @throws QueryExecutionException
     * @throws InvalidArgumentException
     * @throws NotFoundException
     */
    public function handle(GetAppointmentCommand $command): CommandResult
    {
        /** @var AbstractUser $user */
        $user = $command->authorize();

        $result = new CommandResult();

        /** @var UserApplicationService $userAS */
        $userAS = $this->container->get('application.user.service');

        /** @var AbstractCustomFieldApplicationService $customFieldService */
        $customFieldService = $this->container->get('application.customField.service');

        /** @var AppointmentApplicationService $appointmentAS */
        $appointmentAS = $this->container->get('application.booking.appointment.service');

        /** @var PackageCustomerServiceRepository $packageCustomerServiceRepository */
        $packageCustomerServiceRepository = $this->container->get('domain.bookable.packageCustomerService.repository');

        /** @var AppointmentRepository $appointmentRepo */
        $appointmentRepo = $this->container->get('domain.booking.appointment.repository');

        /** @var ServiceRepository $serviceRepository */
        $serviceRepository = $this->container->get('domain.bookable.service.repository');

        /** @var CustomerApplicationService $customerAS */
        $customerAS = $this->container->get('application.user.customer.service');

        /** @var ProviderApplicationService $providerAS */
        $providerAS = $this->container->get('application.user.provider.service');

        /** @var CustomFieldRepository $customFieldRepository */
        $customFieldRepository = $this->container->get('domain.customField.repository');

        $appointmentId = (int)$command->getField('id');

        try {
            /** @var Appointment $appointment */
            $appointment = $appointmentRepo->getById($appointmentId);
        } catch (InvalidArgumentException $e) {
            if ($appointmentRepo->getByIdWithoutBookings($appointmentId) === null) {
                throw new NotFoundException('Appointment not found');
            }

            throw $e;
        }

        if ($userAS->isProvider($user) && $user->getId()->getValue() !== $appointment->getProviderId()->getValue()) {
            throw new AccessDeniedException('You are not allowed to read appointment');
        }

        // TODO: Redesign - check if could be removed, if every appointment call needs the same data returned
        $getDrawerInfo = !empty($command->getField('params')['drawer']);

        if ($userAS->isCustomer($user) && !$customerAS->hasCustomerBooking($appointment->getBookings(), $user)) {
            throw new AccessDeniedException('You are not allowed to read appointment');
        }

        /** @var PaymentRepository $paymentRepository */
        $paymentRepository = $this->container->get('domain.payment.repository');

        $bookingIds = [];

        $customerAS->removeBookingsForOtherCustomers($user, new Collection([$appointment]));

        $timeZone = !empty($command->getField('params')['timeZone'])
            ? $command->getField('params')['timeZone']
            : ($user && $user->getType() === Entities::PROVIDER ? $providerAS->getUserTimeZone($user) : null);

        if ($timeZone) {
            $appointment->getBookingStart()->getValue()->setTimezone(new DateTimeZone($timeZone));

            $appointment->getBookingEnd()->getValue()->setTimezone(new DateTimeZone($timeZone));
        }

        /** @var SettingsService $settingsDS */
        $settingsDS = $this->container->get('domain.settings.service');

        $badges = $settingsDS->isFeatureEnabled('employeeBadge')
            ? $settingsDS->getSetting('roles', 'providerBadges')
            : [];

        $badge = !empty($badges['badges']) && $appointment->getProvider()->getBadgeId() ?
            array_filter(
                $badges['badges'],
                function ($badge) use ($appointment) {
                    return $badge['id'] === $appointment->getProvider()->getBadgeId()->getValue();
                }
            )
            : null;

        $bookingsPrice = 0;
        $paidPrice     = 0;
        $bookedSpots   = 0;
        $bookings      = [];

        /** @var PaymentApplicationService $paymentAS */
        $paymentAS = $this->container->get('application.payment.service');

        /** @var AppointmentReservationService $reservationService */
        $reservationService = $this->container->get('application.reservation.service')->get(Entities::APPOINTMENT);

        /** @var Collection $customFieldsCollection */
        $customFieldsCollection = $customFieldRepository->getAll([], false);

        /** @var CustomerBooking $booking */
        foreach ($appointment->getBookings()->getItems() as $booking) {
            /** @var Payment $payment */
            foreach ($booking->getPayments()->getItems() as $payment) {
                if ($payment->getParentId() && $payment->getParentId()->getValue()) {
                    try {
                        /** @var Payment $parentPayment */
                        $parentPayment = $paymentRepository->getById($payment->getParentId()->getValue());

                        $bookingIds[] = $parentPayment->getCustomerBookingId()->getValue();
                    } catch (\Exception $e) {
                    }
                }

                /** @var Collection $relatedPayments */
                $relatedPayments = $paymentRepository->getByEntityId(
                    $payment->getParentId() ? $payment->getParentId()->getValue() : $payment->getId()->getValue(),
                    'parentId'
                );

                /** @var Payment $relatedPayment */
                foreach ($relatedPayments->getItems() as $relatedPayment) {
                    $bookingIds[] = $relatedPayment->getCustomerBookingId()->getValue();
                }
            }
        }

        $params = $command->getField('params');

        // Customers only get their own recurring bookings, whatever customerId they send.
        $recurringCustomerCriteria = $userAS->isCustomer($user)
            ? ['customersOrBookers' => [$user->getId()->getValue()]]
            : ['customerId' => !empty($params['customerId']) ? $params['customerId'] : null];

        /** @var Collection $recurringAppointments */
        $recurringAppointments = $bookingIds ? $appointmentRepo->getFiltered(
            array_merge(
                ['bookingIds' => array_unique($bookingIds)],
                $recurringCustomerCriteria
            )
        ) : $appointmentRepo->getFiltered(
            [
                'parentId' => $appointment->getParentId() ?
                    $appointment->getParentId()->getValue() : $appointment->getId()->getValue()
            ]
        );

        if ($recurringAppointments->keyExists($appointment->getId()->getValue())) {
            $recurringAppointments->deleteItem($appointment->getId()->getValue());
        }

        // Recurring siblings can hold other customers' bookings, so strip everything that isn't the customer's own.
        $customerAS->removeBookingsForOtherCustomers($user, $recurringAppointments);

        foreach ($recurringAppointments->keys() as $key) {
            if ($recurringAppointments->getItem($key)->getBookings()->length() === 0) {
                $recurringAppointments->deleteItem($key);
            }
        }

        // tags and the internal note are admin data, customers don't get them
        $isCustomer = $userAS->isCustomer($user);

        $appointmentTags = [];

        $appointmentTagIds = [];

        if (!$isCustomer) {
            /** @var TagApplicationService $tagAS */
            $tagAS = $this->container->get('application.tag.service');

            $appointmentId = $appointment->getId()->getValue();

            $appointmentTags = $tagAS->getForEntities([$appointmentId], Entities::APPOINTMENT)[$appointmentId] ?? [];

            // the ids are returned even with the feature off, so a save after it is turned back on keeps the tag
            $appointmentTagIds = array_column($appointmentTags, 'id');

            if (!$settingsDS->isFeatureEnabled('appointmentTags')) {
                $appointmentTags = [];
            }
        }

        $appointmentArray = $appointment->toArray();

        if (!$isCustomer) {
            $appointmentArray['appointmentTagIds'] = $appointmentTagIds;
        }

        if (!empty($appointmentArray['lessonSpace'])) {
            /** @var SettingsService $settingsDS */
            $settingsDS = $this->container->get('domain.settings.service');

            $lessonSpaceApiKey    = $settingsDS->getSetting('lessonSpace', 'apiKey');
            $lessonSpaceEnabled   = $settingsDS->getSetting('lessonSpace', 'enabled');
            $lessonSpaceCompanyId = $settingsDS->getSetting('lessonSpace', 'companyId');
            if ($lessonSpaceEnabled && $lessonSpaceApiKey && $lessonSpaceCompanyId) {
                /** @var AbstractLessonSpaceService $lessonSpaceService */
                $lessonSpaceService = $this->container->get('infrastructure.lesson.space.service');
                $spaceId            = explode("https://www.thelessonspace.com/space/", $appointmentArray['lessonSpace']);
                if ($spaceId && count($spaceId) > 1) {
                    $appointmentArray['lessonSpaceDetails'] = $lessonSpaceService->getSpace($lessonSpaceApiKey, $lessonSpaceCompanyId, $spaceId[1]);
                }
            }
        }

        if (isset($appointmentArray['notifyParticipants'])) {
            $appointmentArray['notifyParticipants'] = intval($appointmentArray['notifyParticipants']);
        }
        if (isset($appointmentArray['createPaymentLinks'])) {
            $appointmentArray['createPaymentLinks'] = intval($appointmentArray['createPaymentLinks']);
        }

        if (!empty($appointmentArray['bookings']) && is_array($appointmentArray['bookings'])) {
            $bookingIds = [];

            foreach ($appointmentArray['bookings'] as $booking) {
                if (!empty($booking['id'])) {
                    $bookingIds[] = (int)$booking['id'];
                }
            }

            if ($bookingIds) {
                /** @var \AmeliaBooking\Infrastructure\Repository\Review\ReviewRepository $reviewRepository */
                $reviewRepository = $this->container->get('domain.review.repository');
                $existingReviewBookingIds = array_flip(
                    $reviewRepository->getExistingCustomerBookingIds($bookingIds)
                );

                foreach ($appointmentArray['bookings'] as $index => $booking) {
                    $bookingId = !empty($booking['id']) ? (int)$booking['id'] : 0;
                    $appointmentArray['bookings'][$index]['hasReview'] = isset($existingReviewBookingIds[$bookingId]);
                }
            }
        }

        $service = $serviceRepository->getByCriteria(
            ['services' => [$appointment->getServiceId()->getValue()]]
        )->getItem($appointment->getServiceId()->getValue());

        if ($getDrawerInfo) {
            $wcTax = 0;
            $wcDiscount = 0;
            $hasReviewByBookingId = [];

            if (!empty($appointmentArray['bookings']) && is_array($appointmentArray['bookings'])) {
                foreach ($appointmentArray['bookings'] as $existingBooking) {
                    if (!empty($existingBooking['id'])) {
                        $hasReviewByBookingId[(int)$existingBooking['id']] = !empty($existingBooking['hasReview']);
                    }
                }
            }

            /** @var CustomerBooking $booking */
            foreach ($appointment->getBookings()->getItems() as $booking) {
                $ivyEntryId = $booking->getIvyEntryId() ? $booking->getIvyEntryId()->getValue() : null;

                if ($booking->getPackageCustomerService()) {
                    /** @var Collection $packageCustomerServices */
                    $packageCustomerServices = $packageCustomerServiceRepository->getByCriteria(
                        [
                            'ids'   => [$booking->getPackageCustomerService()->getId()->getValue()],
                        ]
                    );

                    /** @var PackageCustomerService $packageCustomerService */
                    foreach ($packageCustomerServices->getItems() as $packageCustomerService) {
                        /** @var PackageCustomer $packageCustomer */
                        $packageCustomer = $packageCustomerService->getPackageCustomer();

                        $ivyEntryId = $packageCustomer && $packageCustomer->getIvyEntryId()
                            ? $packageCustomer->getIvyEntryId()->getValue()
                            : null;
                    }
                }

                $customFields   = [];
                $bookingPrice   = $paymentAS->calculateAppointmentPrice($booking->toArray(), 'appointment');
                $bookingsPrice += $bookingPrice;

                $bookedSpots += $booking->getPersons()->getValue();

                // Create bookable with extras to properly calculate payment amount
                $bookableWithExtras = $paymentAS->createBookableWithExtras($booking->toArray(), 'appointment');
                $bookingPaymentAmount = $reservationService->getPaymentAmount($booking, $bookableWithExtras, true);

                $bookingPaidPrice = 0;
                $paymentMethods   = [];
                $wcOrderUrls      = [];
                foreach ($booking->getPayments()->toArray() as $paymentItem) {
                    $paymentMethods[] = $paymentItem['gateway'];
                    if ($paymentItem['status'] === 'paid' || $paymentItem['status'] === 'partiallyPaid') {
                        $bookingPaidPrice += $paymentItem['amount'];
                    }

                    $paymentAS->addWcFields($paymentItem);

                    $wcTax += !empty($paymentItem['wcItemTaxValue']) ? $paymentItem['wcItemTaxValue'] : 0;

                    $wcDiscount += !empty($paymentItem['wcItemCouponValue']) ? $paymentItem['wcItemCouponValue'] : 0;

                    if (!empty($paymentItem['wcOrderId'])) {
                        $wcOrderUrls[$paymentItem['wcOrderId']] = $paymentItem['wcOrderUrl'];
                    }
                }

                $paidPrice += $bookingPaidPrice;

                $customerBirthday = $booking->getCustomer() && $booking->getCustomer()->getBirthday() ?
                    $booking->getCustomer()->getBirthday()->getValue()->format('Y-m-d') :
                    null;

                if ($booking->getCustomFields() && $booking->getCustomFields()->getValue()) {
                    $customFields = $customFieldService->reformatCustomField($booking, $customFields, $customFieldsCollection);
                }

                $total = $bookingPaymentAmount['subtotal']
                    + $bookingPaymentAmount['total_tax']
                    + $wcTax
                    - $bookingPaymentAmount['discount']
                    - $bookingPaymentAmount['deduction']
                    - $wcDiscount;

                $drawerBooking = [
                    'id' => $booking->getId()->getValue(),
                    'customer' => $booking->getCustomer() ? array_merge($booking->getCustomer()->toArray(), ['birthday' => $customerBirthday]) : null,
                    'bookedBy' => $booking->getBookedByData(),
                    'status' => $booking->getStatus()->getValue(),
                    'isPackageBooking' => !!$booking->getPackageCustomerService(),
                    'payment' => [
                        'paymentMethods' => $paymentMethods,
                        'wcOrderUrls' => $wcOrderUrls,
                        'status' => $paymentAS->getFullStatus($booking->toArray(), 'appointment'),
                        'total' => $total,
                        'tax' => $bookingPaymentAmount['total_tax'],
                        'wcTax' => $wcTax,
                        'discount' => $bookingPaymentAmount['discount'] + $bookingPaymentAmount['deduction'],
                        'couponCode' => $booking->getCoupon() && $booking->getCoupon()->getCode()
                            ? $booking->getCoupon()->getCode()->getValue()
                            : null,
                        'wcDiscount' => $wcDiscount,
                        'price' => $bookingPaymentAmount['bookable'],
                        'extras' => $bookingPaymentAmount['subtotal'] - $bookingPaymentAmount['bookable'],
                        'subtotal' => $bookingPaymentAmount['subtotal'],
                        'paid' => $bookingPaidPrice,
                        'due' => max($total - $bookingPaidPrice, 0),
                        'id' => $booking->getPayments()->length() > 0 ? $booking->getPayments()->toArray()[0]['id'] : null,
                        'squarePosCheckoutId' => $paymentAS->getPendingSquarePosCheckoutId(
                            $booking->getPayments()->toArray()
                        ),
                        'squarePosAmount' => $paymentAS->getPendingSquarePosAmount(
                            $booking->getPayments()->toArray()
                        ),
                    ],
                    'bookedSpots' => $booking->getPersons()->getValue(),
                    'customFields' => $customFields,
                    'extras' => $booking->getExtras() ? array_map(
                        function ($extra) use ($service) {
                            $serviceExtra = $service->getExtras()->keyExists($extra['extraId'])
                                ? $service->getExtras()->getItem($extra['extraId'])
                                : null;
                            return array_merge(
                                $extra,
                                ['name' => $serviceExtra ? $serviceExtra->getName()->getValue() : null]
                            );
                        },
                        $booking->getExtras()->toArray()
                    ) : null,
                    'duration' => $booking->getDuration()
                        ? $booking->getDuration()->getValue()
                        : $service->getDuration()->getValue(),
                    'hasReview' => !empty($hasReviewByBookingId[$booking->getId()->getValue()]),
                    'ivyEntryId' => $ivyEntryId,
                    'ivyEntryFields' => $ivyEntryId ? IvyFormsService::getEntryFields($ivyEntryId) : [],
                ];

                if ($command->isMobilePage()) {
                    $drawerBooking['bookedById'] = $booking->getBookedById() ? $booking->getBookedById()->getValue() : null;
                }

                $bookings[] = $drawerBooking;
            }

            $serviceSettingsRaw = $service->getSettings() ? $service->getSettings()->getValue() : null;
            $waitingListEnabled = false;
            if (!empty($serviceSettingsRaw)) {
                $serviceSettings = json_decode($serviceSettingsRaw, true);
                if (isset($serviceSettings['waitingList']['enabled'])) {
                    $waitingListEnabled = (bool)$serviceSettings['waitingList']['enabled'];
                }
            }

            $appointmentArray = [
                'id' => $appointment->getId()->getValue(),
                'employee' => $appointment->getProvider() ? [
                    'id' => $appointment->getProvider()->getId()->getValue(),
                    'firstName' => $appointment->getProvider()->getFirstName()->getValue(),
                    'lastName' => $appointment->getProvider()->getLastName() ? $appointment->getProvider()->getLastName()->getValue() : null,
                    'picture' => $appointment->getProvider()->getPicture() ? $appointment->getProvider()->getPicture()->getThumbPath() : null,
                    'badge' => !empty($badge) ? array_values($badge)[0] : null,
                ] : null,
                'location' => $appointment->getLocation() ? [
                    'id' => $appointment->getLocation()->getId()->getValue(),
                    'name' => $appointment->getLocation()->getName() ? $appointment->getLocation()->getName()->getValue() : null
                ] : null,
                'service' => $appointment->getService() ? [
                    'id' => $appointment->getService()->getId()->getValue(),
                    'name' => $appointment->getService()->getName()->getValue(),
                    'color' => $appointment->getService()->getColor() ? $appointment->getService()->getColor()->getValue() : null,
                    'pictureThumbPath' => $appointment->getService()->getPicture() ? $appointment->getService()->getPicture()->getThumbPath() : null,
                    'settings' => [
                        'waitingListEnabled' => $waitingListEnabled,
                    ],
                ] : null,
                'bookingStartDateTime' => $appointment->getBookingStart()->getValue()->format('Y-m-d H:i:s'),
                'bookingEndDateTime' => $appointment->getBookingEnd()->getValue()->format('Y-m-d H:i:s'),
                'recurringCount' => $recurringAppointments->length(),
                'googleMeetLink' => $appointment->getGoogleMeetUrl(),
                'zoomHostLink' => $appointment->getZoomMeeting() ? $appointment->getZoomMeeting()->getStartUrl()->getValue() : null,
                'zoomJoinLink' => $appointment->getZoomMeeting() ? $appointment->getZoomMeeting()->getJoinUrl()->getValue() : null,
                'lessonSpace' => $appointment->getLessonSpace() ? $appointment->getLessonSpace() : null,
                'appointmentTags' => $appointmentTags,
                'microsoftTeamsLink' => $appointment->getMicrosoftTeamsUrl() ? $appointment->getMicrosoftTeamsUrl() : null,
                'note' => !$isCustomer && $appointment->getInternalNotes() ? $appointment->getInternalNotes()->getValue() : null,
                'status' => $appointment->getStatus()->getValue(),
                'bookings' => $bookings,
                'price' => [
                    'total' => $bookingsPrice
                ],
                'paidPrice' => $paidPrice,
                'bookedSpots' => $bookedSpots,
                'cancelable' => $appointmentAS->isCancelable($appointment, $service, $user),
                'reschedulable' => $appointmentAS->isReschedulable($appointment, $service, $user),
            ];
        } else {
            foreach ($appointmentArray['bookings'] as $key => $booking) {
                $appointmentArray['bookings'][$key]['paymentSummary'] = $reservationService->getBookingPaymentSummary(CustomerBookingFactory::create($booking));
            }
        }

        $appointmentArray = apply_filters('amelia_get_appointment_filter', $appointmentArray);

        do_action('amelia_get_appointment', $appointmentArray);

        $recurringArray = $recurringAppointments->toArray();

        if ($userAS->isCustomer($user)) {
            $appointmentArray = SensitiveDataService::stripStaffAppointmentFields($appointmentArray);

            foreach ($recurringArray as $recurringKey => $recurringAppointmentArray) {
                if (is_array($recurringAppointmentArray)) {
                    $recurringArray[$recurringKey] = SensitiveDataService::stripStaffAppointmentFields(
                        $recurringAppointmentArray
                    );
                }
            }
        }

        $result->setResult(CommandResult::RESULT_SUCCESS);
        $result->setMessage('Successfully retrieved appointment');
        $result->setData(
            [
                Entities::APPOINTMENT => $appointmentArray,
                'recurring'           => $recurringArray
            ]
        );

        return $result;
    }
}
