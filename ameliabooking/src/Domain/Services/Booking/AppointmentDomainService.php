<?php

namespace AmeliaBooking\Domain\Services\Booking;

use AmeliaBooking\Domain\Collection\Collection;
use AmeliaBooking\Domain\Common\Exceptions\InvalidArgumentException;
use AmeliaBooking\Domain\Entity\Bookable\Service\Extra;
use AmeliaBooking\Domain\Entity\Bookable\Service\Service;
use AmeliaBooking\Domain\Entity\Booking\Appointment\Appointment;
use AmeliaBooking\Domain\Entity\Booking\Appointment\CustomerBooking;
use AmeliaBooking\Domain\Entity\Booking\Appointment\CustomerBookingExtra;
use AmeliaBooking\Domain\Services\DateTime\DateTimeService;
use AmeliaBooking\Domain\ValueObjects\DateTime\DateTimeValue;
use AmeliaBooking\Domain\ValueObjects\Number\Integer\PositiveInteger;
use AmeliaBooking\Domain\ValueObjects\String\BookingStatus;

/**
 * Class AppointmentDomainService
 *
 * @package AmeliaBooking\Domain\Services\Booking
 */
class AppointmentDomainService
{
    /**
     * Returns an array with bookings statuses count for passed appointment
     *
     * @param Appointment $appointment
     *
     * @return array
     * @throws InvalidArgumentException
     */
    public function getBookingsStatusesCount($appointment)
    {
        $approvedBookings = 0;
        $pendingBookings  = 0;
        $canceledBookings = 0;
        $rejectedBookings = 0;
        $noShowBookings   = 0;
        $waitingBookings  = 0;

        foreach ((array)$appointment->getBookings()->keys() as $customerBookingKey) {
            /** @var CustomerBooking $booking */
            $booking = $appointment->getBookings()->getItem($customerBookingKey);

            switch ($booking->getStatus()->getValue()) {
                case BookingStatus::PENDING:
                    $pendingBookings += $booking->getPersons()->getValue();
                    break;
                case BookingStatus::CANCELED:
                    $canceledBookings += $booking->getPersons()->getValue();
                    break;
                case BookingStatus::REJECTED:
                    $rejectedBookings += $booking->getPersons()->getValue();
                    break;
                case BookingStatus::NO_SHOW:
                    $noShowBookings += $booking->getPersons()->getValue();
                    break;
                case BookingStatus::WAITING:
                    $waitingBookings += $booking->getPersons()->getValue();
                    break;
                default:
                    $approvedBookings += $booking->getPersons()->getValue();
                    break;
            }
        }

        return [
            'approvedBookings' => $approvedBookings,
            'pendingBookings'  => $pendingBookings,
            'canceledBookings' => $canceledBookings,
            'rejectedBookings' => $rejectedBookings,
            'noShowBookings'   => $noShowBookings,
            'waitingBookings'  => $waitingBookings
        ];
    }

    /**
     * @param Service $service
     * @param array   $bookingsCount
     *
     * @return string
     */
    public function getAppointmentStatusWhenEditAppointment($service, $bookingsCount)
    {
        $totalBookings = array_sum($bookingsCount);

        if ($bookingsCount['canceledBookings'] === $totalBookings) {
            return BookingStatus::CANCELED;
        }

        if ($bookingsCount['noShowBookings'] === $totalBookings) {
            return BookingStatus::NO_SHOW;
        }

        if ($bookingsCount['waitingBookings'] === $totalBookings) {
            return BookingStatus::PENDING;
        }

        if ($bookingsCount['rejectedBookings'] === $totalBookings) {
            return BookingStatus::REJECTED;
        }

        if ($bookingsCount['approvedBookings'] === 0 && $bookingsCount['pendingBookings'] === 0) {
            return BookingStatus::CANCELED;
        }

        return $bookingsCount['approvedBookings'] >= $service->getMinCapacity()->getValue() ?
            BookingStatus::APPROVED : BookingStatus::PENDING;
    }

    /**
     * When booking status is changed, find out appointment status.
     *
     * If there is no any more 'approved' and 'pending' bookings, set appointment status to 'canceled' or 'rejected'.
     *
     * If appointment status is 'approved' or 'pending' and minimum capacity condition is not satisfied,
     * set appointment status to 'pending'.
     *
     * @param Service $service
     * @param array   $bookingsCount
     * @param string  $requestedStatus
     *
     * @return string
     */
    public function getAppointmentStatusWhenChangingBookingStatus($service, $bookingsCount, $requestedStatus)
    {
        if ($bookingsCount['approvedBookings'] === 0 && $bookingsCount['pendingBookings'] === 0) {
            return $requestedStatus === BookingStatus::WAITING ? BookingStatus::PENDING : $requestedStatus;
        }

        return $bookingsCount['approvedBookings'] >= $service->getMinCapacity()->getValue() ?
            BookingStatus::APPROVED : BookingStatus::PENDING;
    }

    /**
     * sort and merge appointments by date-time
     *
     * @param Collection $appointments
     *
     * @return Collection
     * @throws InvalidArgumentException
     */
    public function getSortedAndMergedAppointments($appointments)
    {
        $timeStampsData = [];

        /** @var Appointment $appointment */
        foreach ($appointments->getItems() as $index => $appointment) {
            $timeStampStart = $appointment->getBookingStart()->getValue()->getTimestamp();

            $timeStampEnd = $appointment->getBookingEnd()->getValue()->getTimestamp();

            if (!isset($timeStampsData[$timeStampStart])) {
                $timeStampsData[$timeStampStart] = [$timeStampEnd, $index];
            } else {
                /** @var Appointment $passedAppointment */
                $passedAppointment = $appointments->getItem($timeStampsData[$timeStampStart][1]);

                if ($appointment->getBookingEnd()->getValue() > $passedAppointment->getBookingEnd()->getValue()) {
                    $timeStampsData[$timeStampStart] = [$timeStampEnd, $index];
                }
            }
        }

        ksort($timeStampsData);

        $mergedTimeStampsData = [];

        $previousInterval = null;

        foreach ($timeStampsData as $start => $currentInterval) {
            if ($previousInterval !== null && $start <= $previousInterval[1]) {
                if ($currentInterval[0] > $previousInterval[1]) {
                    $mergedTimeStampsData[$previousInterval[0]][0] = $currentInterval[0];
                }
            } else {
                $mergedTimeStampsData[$start] = $currentInterval;

                $previousInterval = [
                    $start,
                    $currentInterval[0],
                    $currentInterval[1]
                ];
            }
        }

        /** @var Collection $sortedAndMergedAppointments */
        $sortedAndMergedAppointments = new Collection();

        foreach ($mergedTimeStampsData as $start => $interval) {
            /** @var Appointment $appointment */
            $appointment = $appointments->getItem($interval[1]);

            $appointment->setBookingStart(
                new DateTimeValue(DateTimeService::getNowDateTimeObject()->setTimestamp($start))
            );

            $appointment->setBookingEnd(
                new DateTimeValue(DateTimeService::getNowDateTimeObject()->setTimestamp($interval[0]))
            );

            $sortedAndMergedAppointments->addItem($appointment);
        }

        return $sortedAndMergedAppointments;
    }

    /**
     * @param array<int|string, mixed> $bookings
     *
     * @return array<int|string, mixed>|null
     */
    public function assignMissingBookingStatuses(
        array $bookings,
        string $defaultStatus,
        int $regularCapacity,
        int $waitingCapacity,
        int $regularPersons,
        int $waitingPersons
    ): ?array {
        foreach ($bookings as $booking) {
            if (empty($booking['status'])) {
                continue;
            }

            $persons = !empty($booking['persons']) ? (int)$booking['persons'] : 1;

            if (in_array($booking['status'], [BookingStatus::APPROVED, BookingStatus::PENDING], true)) {
                $regularPersons += $persons;
            } elseif ($booking['status'] === BookingStatus::WAITING) {
                $waitingPersons += $persons;
            }
        }

        foreach ($bookings as $index => $booking) {
            if (!empty($booking['status'])) {
                continue;
            }

            $persons = !empty($booking['persons']) ? (int)$booking['persons'] : 1;

            if ($regularPersons + $persons <= $regularCapacity) {
                $bookings[$index]['status'] = $defaultStatus;

                $regularPersons += $persons;
            } elseif ($waitingPersons + $persons <= $waitingCapacity) {
                $bookings[$index]['status'] = BookingStatus::WAITING;

                $waitingPersons += $persons;
            } else {
                return null;
            }
        }

        return $bookings;
    }

    /**
     * @param mixed $bookings
     */
    public function hasUniqueCustomers($bookings): bool
    {
        if (!is_array($bookings) || !$bookings) {
            return false;
        }

        $customerIds = [];

        foreach ($bookings as $booking) {
            if (!is_array($booking) || empty($booking['customerId'])) {
                return false;
            }

            $customerId = (int)$booking['customerId'];

            if (in_array($customerId, $customerIds, true)) {
                return false;
            }

            $customerIds[] = $customerId;
        }

        return true;
    }

    /**
     * @param mixed $bookings
     */
    public function hasValidExtras($bookings, Service $service, ?Appointment $storedAppointment = null): bool
    {
        $storedQuantities = $storedAppointment ? $this->getExtraQuantities($storedAppointment) : [];

        $bookingIds = [];

        foreach (is_array($bookings) ? $bookings : [] as $booking) {
            if (!is_array($booking)) {
                return false;
            }

            $bookingId = !empty($booking['id']) ? (int)$booking['id'] : 0;

            if ($bookingId) {
                if (in_array($bookingId, $bookingIds, true)) {
                    return false;
                }

                $bookingIds[] = $bookingId;
            }

            $extraIds = [];

            foreach (!empty($booking['extras']) ? (array)$booking['extras'] : [] as $bookingExtra) {
                $extraId = is_array($bookingExtra) && !empty($bookingExtra['extraId']) ? (int)$bookingExtra['extraId'] : 0;

                if (!$service->getExtras()->keyExists($extraId) || in_array($extraId, $extraIds, true)) {
                    return false;
                }

                /** @var Extra $extra */
                $extra = $service->getExtras()->getItem($extraId);

                /** @var PositiveInteger|null $maxQuantity */
                $maxQuantity = $extra->getMaxQuantity();

                $quantity = filter_var(
                    $bookingExtra['quantity'] ?? null,
                    FILTER_VALIDATE_INT,
                    [
                        'options' => [
                            'min_range' => 1,
                            'max_range' => max(
                                $maxQuantity ? $maxQuantity->getValue() : 1,
                                $storedQuantities[$bookingId][$extraId] ?? 0
                            ),
                        ],
                    ]
                );

                if ($quantity === false) {
                    return false;
                }

                $extraIds[] = $extraId;
            }
        }

        return true;
    }

    /**
     * @return array<int, array<int, int>>
     */
    private function getExtraQuantities(Appointment $appointment): array
    {
        $quantities = [];

        /** @var CustomerBooking $booking */
        foreach ($appointment->getBookings()->getItems() as $booking) {
            /** @var CustomerBookingExtra $bookingExtra */
            foreach ($booking->getExtras()->getItems() as $bookingExtra) {
                $quantities[$booking->getId()->getValue()][$bookingExtra->getExtraId()->getValue()] =
                    $bookingExtra->getQuantity()->getValue();
            }
        }

        return $quantities;
    }
}
