<?php

namespace AmeliaBooking\Application\Commands\Booking\Appointment;

use AmeliaBooking\Application\Commands\CommandHandler;
use AmeliaBooking\Application\Commands\CommandResult;
use AmeliaBooking\Application\Common\Exceptions\AccessDeniedException;
use AmeliaBooking\Application\Services\Bookable\BookableApplicationService;
use AmeliaBooking\Application\Services\Booking\AppointmentApplicationService;
use AmeliaBooking\Application\Services\Entity\EntityApplicationService;
use AmeliaBooking\Application\Services\Tag\TagApplicationService;
use AmeliaBooking\Application\Services\User\UserApplicationService;
use AmeliaBooking\Domain\Common\Exceptions\BookingUnavailableException;
use AmeliaBooking\Domain\Common\Exceptions\CustomerBookedException;
use AmeliaBooking\Domain\Common\Exceptions\InvalidArgumentException;
use AmeliaBooking\Domain\Collection\Collection;
use AmeliaBooking\Domain\Entity\Bookable\Service\Service;
use AmeliaBooking\Domain\Entity\Booking\Appointment\Appointment;
use AmeliaBooking\Domain\Entity\Booking\Appointment\CustomerBooking;
use AmeliaBooking\Domain\Entity\Coupon\Coupon;
use AmeliaBooking\Domain\Entity\Entities;
use AmeliaBooking\Domain\Entity\Payment\Payment;
use AmeliaBooking\Domain\Entity\User\AbstractUser;
use AmeliaBooking\Domain\Services\Booking\AppointmentDomainService;
use AmeliaBooking\Domain\Services\DateTime\DateTimeService;
use AmeliaBooking\Domain\Services\Reservation\ReservationServiceInterface;
use AmeliaBooking\Domain\Services\Settings\SettingsService;
use AmeliaBooking\Domain\ValueObjects\PositiveDuration;
use AmeliaBooking\Domain\ValueObjects\String\BookingStatus;
use AmeliaBooking\Domain\ValueObjects\String\Description;
use AmeliaBooking\Infrastructure\Common\Exceptions\NotFoundException;
use AmeliaBooking\Infrastructure\Common\Exceptions\QueryExecutionException;
use AmeliaBooking\Infrastructure\Repository\Booking\Appointment\AppointmentRepository;
use AmeliaBooking\Infrastructure\Repository\Coupon\CouponRepository;
use Exception;

/**
 * Class AddAppointmentCommandHandler
 *
 * @package AmeliaBooking\Application\Commands\Booking\Appointment
 */
class AddAppointmentCommandHandler extends CommandHandler
{
    /**
     * @var array
     */
    public $mandatoryFields = [
        'bookings',
        'bookingStart',
        'notifyParticipants',
        'serviceId',
        'providerId'
    ];

    /**
     * @param AddAppointmentCommand $command
     *
     * @return CommandResult
     * @throws AccessDeniedException
     * @throws NotFoundException
     * @throws InvalidArgumentException
     * @throws QueryExecutionException
     * @throws Exception
     */
    public function handle(AddAppointmentCommand $command): CommandResult
    {
        /** @var AbstractUser $user */
        $user = $command->authorize();

        $result = new CommandResult();

        /** @var UserApplicationService $userAS */
        $userAS = $this->getContainer()->get('application.user.service');
        /** @var SettingsService $settingsDS */
        $settingsDS = $this->container->get('domain.settings.service');

        if (!$user) {
            throw new AccessDeniedException('You are not allowed to add appointments because you are not logged in');
        }

        if ($userAS->isCustomer($user)) {
            throw new AccessDeniedException('You are not allowed to add appointment');
        }

        if ($userAS->isProvider($user)) {
            if (!$settingsDS->getSetting('roles', 'allowWriteAppointments')) {
                throw new AccessDeniedException('You are not allowed to add appointments');
            }

            if (!$command->getPermissionService()->userCanWrite($user, Entities::APPOINTMENTS)) {
                throw new AccessDeniedException('You are not allowed to write appointments');
            }

            // A provider may only book for themselves,
            // in the appointment itself and in every recurring occurrence it generates.
            $providerIds = $command->getField('providerId') !== null
                ? [(int)$command->getField('providerId')]
                : [];

            foreach ((array)$command->getField('recurring') as $recurringData) {
                if (!empty($recurringData['providerId'])) {
                    $providerIds[] = (int)$recurringData['providerId'];
                }
            }

            foreach ($providerIds as $providerId) {
                if ($providerId !== $user->getId()->getValue()) {
                    throw new AccessDeniedException(
                        'You are not allowed to add appointments for this provider'
                    );
                }
            }
        }

        try {
            $this->checkMandatoryFields($command);
        } catch (InvalidArgumentException $e) {
            return $this->getInvalidParametersResult($e->getMessage());
        }

        if (!$this->hasValidAppointmentData($command)) {
            return $this->getInvalidParametersResult('Invalid appointment data');
        }

        /** @var AppointmentRepository $appointmentRepository */
        $appointmentRepository = $this->container->get('domain.booking.appointment.repository');
        /** @var AppointmentApplicationService $appointmentAS */
        $appointmentAS = $this->container->get('application.booking.appointment.service');
        /** @var BookableApplicationService $bookableAS */
        $bookableAS = $this->container->get('application.bookable.service');
        /** @var EntityApplicationService $entityService */
        $entityService = $this->container->get('application.entity.service');
        /** @var ReservationServiceInterface $reservationService */
        $reservationService = $this->container->get('application.reservation.service')->get(Entities::APPOINTMENT);
        /** @var AppointmentDomainService $appointmentDS */
        $appointmentDS = $this->container->get('domain.booking.appointment.service');

        $appointmentData = $command->getFields();

        $appointmentData['bookings'] = $this->withoutIds($appointmentData['bookings']);

        if ($missingEntity = $entityService->getMissingEntityForAppointment($appointmentData)) {
            return $entityService->getMissingEntityResponse($missingEntity);
        }

        foreach ($command->getField('recurring') as $recurringData) {
            // Generated occurrences omit bookings, serviceId, and providerId and inherit them below.
            $recurringData = array_merge(
                $recurringData,
                [
                    'bookings'   => !empty($recurringData['bookings']) ?
                        $recurringData['bookings'] : $appointmentData['bookings'],
                    'providerId' => !empty($recurringData['providerId']) ?
                        $recurringData['providerId'] : $appointmentData['providerId'],
                    'serviceId'  => !empty($recurringData['serviceId']) ?
                        $recurringData['serviceId'] : $appointmentData['serviceId'],
                ]
            );

            if (!$appointmentDS->hasUniqueCustomers($recurringData['bookings'])) {
                return $this->getInvalidParametersResult('Invalid appointment data');
            }

            if ($missingEntity = $entityService->getMissingEntityForAppointment($recurringData)) {
                return $entityService->getMissingEntityResponse($missingEntity);
            }

            /** @var Service|null $recurringService */
            $recurringService = $bookableAS->getAppointmentService(
                $recurringData['serviceId'],
                $recurringData['providerId']
            );

            if ($recurringService && !$appointmentDS->hasValidExtras($recurringData['bookings'], $recurringService)) {
                return $this->getInvalidParametersResult('Invalid appointment data');
            }
        }

        $paymentData = !empty($command->getField('payment')) ? array_merge($command->getField('payment'), ['isBackendBooking' => true]) :
            ['amount' => 0, 'gateway' => 'onSite', 'isBackendBooking' => true];

        /** @var Service|null $service */
        $service = $bookableAS->getAppointmentService($appointmentData['serviceId'], $appointmentData['providerId']);

        if ($service && !$appointmentDS->hasValidExtras($appointmentData['bookings'], $service)) {
            return $this->getInvalidParametersResult('Invalid appointment data');
        }

        $convertedAppointmentData = $appointmentData;

        $appointmentAS->convertTime($convertedAppointmentData);

        $missingStatusIndexes = array_keys(
            array_filter(
                $appointmentData['bookings'],
                function ($bookingData) {
                    return empty($bookingData['status']);
                }
            )
        );

        if ($service) {
            $bookings = $appointmentAS->assignMissingBookingStatuses(
                $appointmentData['bookings'],
                $service,
                (int)$appointmentData['providerId'],
                $convertedAppointmentData['bookingStart']
            );

            if ($bookings === null) {
                return $appointmentAS->getCapacityExceededResult();
            }

            $appointmentData['bookings'] = $bookings;
        }

        $appointmentData = apply_filters('amelia_before_appointment_added_filter', $appointmentData, $service ? $service->toArray() : null, $paymentData);

        do_action('amelia_before_appointment_added', $appointmentData, $service ? $service->toArray() : null, $paymentData);

        $appointmentAS->convertTime($appointmentData);

        $reservationService->manageTaxes($appointmentData);

        $tagId = $this->resolveTagId($appointmentData['appointmentTagIds'] ?? null);

        $appointmentRepository->beginTransaction();

        $ignoredData = [];

        /** @var Collection $recurringAppointments */
        $recurringAppointments = new Collection();

        /** @var Appointment $existingAppointment */
        $existingAppointment = $appointmentAS->getAlreadyBookedAppointment($appointmentData, false, $service);

        /** @var Appointment $appointment */
        $appointment = $appointmentAS->build(
            $existingAppointment ? $existingAppointment->toArray() : $appointmentData,
            $service
        );

        $result = $this->bookAppointment(
            $appointment,
            $existingAppointment,
            $service,
            $appointmentData,
            $paymentData,
            $ignoredData,
            $tagId
        );

        if ($result->getResult() === CommandResult::RESULT_ERROR) {
            $appointmentRepository->rollback();

            $this->restoreAppointment($appointment, $ignoredData);

            return $result;
        }

        foreach ($appointmentData['bookings'] as $bookingData) {
            $paymentData['customerPaymentParentId'][(int)$bookingData['customerId']] = null;
            $paymentData['customerPaymentInvoiceNumber'][(int)$bookingData['customerId']] = null;
        }

        /** @var CustomerBooking $booking */
        foreach ($appointment->getBookings()->getItems() as $booking) {
            if (
                $booking->getCustomerId() &&
                $booking->getCustomerId()->getValue() &&
                $booking->getPayments() &&
                $booking->getPayments()->keyExists(0)
            ) {
                /** @var Payment $payment */
                $payment = $booking->getPayments()->getItem(0);

                if (array_key_exists($booking->getCustomerId()->getValue(), $paymentData['customerPaymentParentId'])) {
                    $paymentData['customerPaymentParentId'][$booking->getCustomerId()->getValue()]
                        = $payment->getId()->getValue();
                }

                if (array_key_exists($booking->getCustomerId()->getValue(), $paymentData['customerPaymentInvoiceNumber'])) {
                    $paymentData['customerPaymentInvoiceNumber'][$booking->getCustomerId()->getValue()]
                        = $payment->getInvoiceNumber() ? $payment->getInvoiceNumber()->getValue() : null;
                }
            }
        }

        $recurringResults = [];

        foreach ($command->getField('recurring') as $recurringData) {
            $recurringAppointmentData = array_merge(
                $appointmentData,
                [
                    'bookingStart'       => $recurringData['bookingStart'],
                    'locationId'         => !empty($recurringData['locationId']) ?
                        $recurringData['locationId'] : ($appointmentData['locationId'] ?? null),
                    'providerId'         => !empty($recurringData['providerId']) ?
                        $recurringData['providerId'] : $appointmentData['providerId'],
                    'serviceId'          => !empty($recurringData['serviceId']) ?
                        $recurringData['serviceId'] : $appointmentData['serviceId'],
                    'bookings'           => !empty($recurringData['bookings']) ?
                        $this->withoutIds($recurringData['bookings']) :
                        $this->withoutStatuses($appointmentData['bookings'], $missingStatusIndexes),
                    'timeZone'           => !empty($recurringData['timeZone']) ?
                        $recurringData['timeZone'] : ($appointmentData['timeZone'] ?? null),
                    // Cart appointments carry their own values, generated recurring occurrences
                    // omit the keys and keep the ones from the appointment they repeat
                    'internalNotes'      => array_key_exists('internalNotes', $recurringData) ?
                        $recurringData['internalNotes'] : ($appointmentData['internalNotes'] ?? null),
                    'notifyParticipants' => array_key_exists('notifyParticipants', $recurringData) ?
                        $recurringData['notifyParticipants'] : $appointmentData['notifyParticipants'],
                    'lessonSpace'        => array_key_exists('lessonSpace', $recurringData) ?
                        $recurringData['lessonSpace'] : ($appointmentData['lessonSpace'] ?? null),
                    'parentId'           => $appointment->getId()->getValue(),
                ]
            );

            $appointmentAS->convertTime($recurringAppointmentData);

            $reservationService->manageTaxes($recurringAppointmentData);

            /** @var Service|null $recurringService */
            $recurringService = $bookableAS->getAppointmentService(
                $recurringAppointmentData['serviceId'],
                $recurringAppointmentData['providerId']
            );

            $recurringBookings = $recurringService ? $appointmentAS->assignMissingBookingStatuses(
                $recurringAppointmentData['bookings'],
                $recurringService,
                (int)$recurringAppointmentData['providerId'],
                $recurringAppointmentData['bookingStart']
            ) : $recurringAppointmentData['bookings'];

            if ($recurringBookings === null) {
                $appointmentRepository->rollback();

                $this->restoreAppointment($appointment, $ignoredData);

                /** @var Appointment $savedRecurringAppointment */
                foreach ($recurringAppointments->getItems() as $savedRecurringAppointment) {
                    $this->restoreAppointment($savedRecurringAppointment, $ignoredData);
                }

                return $appointmentAS->getCapacityExceededResult();
            }

            $recurringAppointmentData['bookings'] = $recurringBookings;

            /** @var Appointment $existingRecurringAppointment */
            $existingRecurringAppointment = $appointmentAS->getAlreadyBookedAppointment(
                $recurringAppointmentData,
                false,
                $recurringService
            );

            /** @var Appointment $recurringAppointment */
            $recurringAppointment = $appointmentAS->build(
                $existingRecurringAppointment ? $existingRecurringAppointment->toArray() : $recurringAppointmentData,
                $recurringService
            );

            // cart appointments carry their own tag, generated recurring occurrences keep the appointment's
            $result = $this->bookAppointment(
                $recurringAppointment,
                $existingRecurringAppointment,
                $recurringService,
                $recurringAppointmentData,
                $paymentData,
                $ignoredData,
                array_key_exists('appointmentTagIds', $recurringData) ?
                    $this->resolveTagId($recurringData['appointmentTagIds']) : $tagId
            );

            if ($result->getResult() === CommandResult::RESULT_ERROR) {
                $appointmentRepository->rollback();

                $this->restoreAppointment($appointment, $ignoredData);

                $this->restoreAppointment($recurringAppointment, $ignoredData);

                /** @var Appointment $savedRecurringAppointment */
                foreach ($recurringAppointments->getItems() as $savedRecurringAppointment) {
                    $this->restoreAppointment($savedRecurringAppointment, $ignoredData);
                }

                return $result;
            }

            $recurringAppointments->addItem($recurringAppointment);
        }

        /** @var Appointment $recurringAppointment */
        foreach ($recurringAppointments->getItems() as $recurringAppointment) {
            $recurringResults[] = [
                Entities::APPOINTMENT => $recurringAppointment->toArray(),
            ];
        }

        $result->setResult(CommandResult::RESULT_SUCCESS);
        $result->setMessage('Successfully added new appointment');
        $result->setData(
            [
                Entities::APPOINTMENT => $appointment->toArray(),
                'recurring'           => $recurringResults,
                'isCart'              => $command->getField('isCart'),
            ]
        );

        $appointmentRepository->commit();

        do_action('amelia_after_appointment_added', $appointment ? $appointment->toArray() : null, $service ? $service->toArray() : null, $paymentData);

        return $result;
    }

    /**
     * @param array<int|string, mixed> $bookings
     *
     * @return array<int|string, mixed>
     */
    private function withoutIds(array $bookings): array
    {
        foreach ($bookings as $index => $booking) {
            if (is_array($booking)) {
                unset($bookings[$index]['id'], $bookings[$index]['bookedById'], $bookings[$index]['bookedBy']);
            }
        }

        return $bookings;
    }

    /**
     * @param array<int|string, mixed> $bookings
     * @param array<int, int|string>   $indexes
     *
     * @return array<int|string, mixed>
     */
    private function withoutStatuses(array $bookings, array $indexes): array
    {
        foreach ($indexes as $index) {
            unset($bookings[$index]['status']);
        }

        return $bookings;
    }

    private function hasValidAppointmentData(AddAppointmentCommand $command): bool
    {
        /** @var AppointmentDomainService $appointmentDS */
        $appointmentDS = $this->container->get('domain.booking.appointment.service');

        if (!$appointmentDS->hasUniqueCustomers($command->getField('bookings'))) {
            return false;
        }

        $bookingStart = $command->getField('bookingStart');

        if (!is_string($bookingStart) || !DateTimeService::isValidDateTimeString($bookingStart)) {
            return false;
        }

        $timeZone = $command->getField('timeZone');

        return empty($timeZone) || (is_string($timeZone) && DateTimeService::isValidTimeZone($timeZone));
    }

    /**
     * @param Appointment $appointment
     * @param array       $ignoredData
     *
     * @return void
     * @throws QueryExecutionException
     */
    private function restoreAppointment($appointment, $ignoredData): void
    {
        /** @var AppointmentApplicationService $appointmentAS */
        $appointmentAS = $this->container->get('application.booking.appointment.service');

        /** @var AppointmentRepository $appointmentRepository */
        $appointmentRepository = $this->container->get('domain.booking.appointment.repository');

        $appointmentId = $appointment->getId() ? $appointment->getId()->getValue() : null;

        // Fallback cleanup: rollback() is a no-op on non-InnoDB tables and when a nested
        // transaction in the booking flow has already committed the outer one. If the row
        // is gone the rollback did its job and there is nothing left to clean up.
        if ($appointmentId && !$appointmentRepository->getIds(['id' => [$appointmentId]])) {
            return;
        }

        $appointmentAS->delete($appointment, $ignoredData);

        if ($appointmentId && !empty($ignoredData[$appointmentId])) {
            foreach (['status', 'bookingEnd', 'internalNotes'] as $field) {
                if (array_key_exists($field, $ignoredData[$appointmentId])) {
                    $appointmentRepository->updateFieldById(
                        $appointmentId,
                        $ignoredData[$appointmentId][$field],
                        $field
                    );
                }
            }
        }
    }

    /**
     * @param Appointment $appointment
     * @param Appointment $existingAppointment
     * @param Service     $service
     * @param array       $appointmentData
     * @param array       $paymentData
     * @param array       $ignoredData
     * @param int|null    $tagId
     *
     * @return CommandResult
     */
    private function bookAppointment(
        $appointment,
        $existingAppointment,
        $service,
        $appointmentData,
        $paymentData,
        &$ignoredData,
        ?int $tagId
    ): CommandResult {
        $result = new CommandResult();

        /** @var AppointmentApplicationService $appointmentAS */
        $appointmentAS = $this->container->get('application.booking.appointment.service');

        /** @var CouponRepository $couponRepository */
        $couponRepository = $this->getContainer()->get('domain.coupon.repository');

        $maxDuration = 0;

        /** @var CustomerBooking $booking */
        foreach ($appointment->getBookings()->getItems() as $booking) {
            if (
                $booking->getDuration() &&
                $booking->getStatus() &&
                $booking->getDuration()->getValue() > $maxDuration &&
                (
                    $booking->getStatus()->getValue() === BookingStatus::APPROVED ||
                    $booking->getStatus()->getValue() === BookingStatus::PENDING
                )
            ) {
                $maxDuration = $booking->getDuration()->getValue();
            }

            $couponId = $booking->getCoupon() && $booking->getCoupon()->getId() && $booking->getCoupon()->getId()->getValue()
                ? $booking->getCoupon()->getId()->getValue()
                : ($booking->getCouponId() && $booking->getCouponId()->getValue() ? $booking->getCouponId()->getValue() : null);

            if ($couponId) {
                /** @var Coupon $coupon */
                $coupon = $couponRepository->getById($couponId);

                $booking->setCoupon($coupon ? $coupon : null);
            }
        }

        if ($maxDuration) {
            $service->setDuration(new PositiveDuration($maxDuration));
        }

        $newNotes = isset($appointmentData['internalNotes']) ? (string)$appointmentData['internalNotes'] : '';

        if ($existingAppointment && $newNotes !== '') {
            $existingNotes = $existingAppointment->getInternalNotes() ?
                $existingAppointment->getInternalNotes()->getValue() : '';

            $appointment->setInternalNotes(
                new Description($existingNotes !== '' ? $existingNotes . PHP_EOL . PHP_EOL . $newNotes : $newNotes)
            );
        }

        if ($existingAppointment !== null) {
            $existingAppointmentId = $existingAppointment->getId()->getValue();

            $ignoredData[$existingAppointmentId] = [
                'status'        => $existingAppointment->getStatus()->getValue(),
                'bookingEnd'    => DateTimeService::getCustomDateTimeInUtc(
                    $existingAppointment->getBookingEnd()->getValue()->format('Y-m-d H:i:s')
                ),
                'internalNotes' => $existingAppointment->getInternalNotes() ?
                    $existingAppointment->getInternalNotes()->getValue() : null,
                'bookingsIds'   => [],
            ];

            /** @var CustomerBooking $booking */
            foreach ($existingAppointment->getBookings()->getItems() as $booking) {
                $ignoredData[$existingAppointmentId]['bookingsIds'][$booking->getId()->getValue()] = true;
            }
        }

        try {
            $appointmentAS->addOrEditAppointment(
                $appointment,
                $existingAppointment,
                $service,
                $appointmentData,
                $paymentData
            );

            // without a tag, a booking merged into an existing appointment keeps that appointment's tag
            if ($tagId) {
                /** @var TagApplicationService $tagAS */
                $tagAS = $this->container->get('application.tag.service');

                $tagAS->setForEntity($appointment->getId()->getValue(), Entities::APPOINTMENT, $tagId);
            }
        } catch (CustomerBookedException $e) {
            $result->setResult(CommandResult::RESULT_ERROR);
            $result->setMessage($e->getMessage());
            $result->setData(
                [
                    'customerAlreadyBooked' => true
                ]
            );

            return $result;
        } catch (BookingUnavailableException $e) {
            $result->setResult(CommandResult::RESULT_ERROR);
            $result->setMessage($e->getMessage());
            $result->setData(
                [
                    'timeSlotUnavailable' => true
                ]
            );

            return $result;
        } catch (Exception $e) {
            $result->setResult(CommandResult::RESULT_ERROR);
            $result->setMessage($e->getMessage());
            $result->setData(
                [
                    'serverError' => true,
                ]
            );

            return $result;
        }

        return $result;
    }

    /**
     * @param mixed $tagIds
     *
     * @return int|null the tag to assign, null when there is none or the feature is off
     * @throws InvalidArgumentException
     * @throws QueryExecutionException
     */
    private function resolveTagId($tagIds): ?int
    {
        /** @var SettingsService $settingsDS */
        $settingsDS = $this->container->get('domain.settings.service');

        if (!is_array($tagIds) || !$settingsDS->isFeatureEnabled('appointmentTags')) {
            return null;
        }

        /** @var TagApplicationService $tagAS */
        $tagAS = $this->container->get('application.tag.service');

        return $tagAS->resolveTagId($tagIds, Entities::APPOINTMENT);
    }
}
