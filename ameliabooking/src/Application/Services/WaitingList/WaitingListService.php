<?php

namespace AmeliaBooking\Application\Services\WaitingList;

use AmeliaBooking\Application\Services\Booking\EventApplicationService;
use AmeliaBooking\Application\Services\Notification\ApplicationNotificationService;
use AmeliaBooking\Domain\Collection\Collection;
use AmeliaBooking\Domain\Common\Exceptions\InvalidArgumentException;
use AmeliaBooking\Domain\Entity\Booking\Appointment\Appointment;
use AmeliaBooking\Domain\Entity\Bookable\Service\Service;
use AmeliaBooking\Domain\Entity\Booking\Appointment\CustomerBooking;
use AmeliaBooking\Domain\Entity\Booking\Event\Event;
use AmeliaBooking\Domain\Entity\Booking\Event\EventTicket;
use AmeliaBooking\Domain\Entity\Booking\Event\CustomerBookingEventTicket;
use AmeliaBooking\Domain\Services\Settings\SettingsService;
use AmeliaBooking\Domain\ValueObjects\BooleanValueObject;
use AmeliaBooking\Domain\ValueObjects\Json;
use AmeliaBooking\Domain\ValueObjects\Number\Integer\IntegerValue;
use AmeliaBooking\Domain\ValueObjects\String\BookingStatus;
use AmeliaBooking\Infrastructure\Repository\User\ProviderRepository;
use AmeliaBooking\Infrastructure\Common\Container;
use AmeliaBooking\Infrastructure\Common\Exceptions\QueryExecutionException;

/**
 * Class WaitingListService
 *
 * Waiting-list helpers for appointments and events (joinability, capacity,
 * and whether a booking should skip the regular slot availability check).
 */
class WaitingListService
{
    /** @var Container */
    private $container;

    /**
     * @param Container $container
     */
    public function __construct(Container $container)
    {
        $this->container = $container;
    }

    /**
     * Notify waiting-list customers that a spot is available for the given appointment.
     *
     * Notifies a waiting customer only when their party fits the seats that are still open.
     *
     * @param Appointment $appointment
     *
     * @throws QueryExecutionException
     */
    public function sendAvailableSpotNotifications($appointment): void
    {
        /** @var Collection $waitingBookings */
        $waitingBookings = new Collection();

        /** @var CustomerBooking $booking */
        foreach ($appointment->getBookings()->getItems() as $booking) {
            if (
                $booking->getStatus()->getValue() === BookingStatus::WAITING &&
                $this->canApproveWaitingBooking($appointment, $booking)
            ) {
                $waitingBookings->addItem($booking);
            }
        }

        if ($waitingBookings->length()) {
            /** @var ApplicationNotificationService $applicationNotificationService */
            $applicationNotificationService = $this->container->get('application.notification.service');

            $applicationNotificationService->sendWaitingListAvailableSpotNotifications(
                $appointment,
                $waitingBookings
            );
        }
    }

    /**
     * Whether a waiting booking fits the seats still open on the appointment.
     *
     * Approved and pending persons already occupy the service capacity. A waiting
     * customer can be approved only when their party is no larger than what remains.
     *
     * @param Appointment     $appointment
     * @param CustomerBooking $booking
     *
     * @return bool
     *
     * @throws QueryExecutionException
     */
    public function canApproveWaitingBooking(Appointment $appointment, CustomerBooking $booking): bool
    {
        /** @var ProviderRepository $providerRepository */
        $providerRepository = $this->container->get('domain.users.providers.repository');

        $capacity = $providerRepository->getMaxCapacityByServiceId(
            $appointment->getProviderId()->getValue(),
            $appointment->getServiceId()->getValue()
        );

        $bookedPersons = 0;

        /** @var CustomerBooking $existingBooking */
        foreach ($appointment->getBookings()->getItems() as $existingBooking) {
            if (
                in_array(
                    $existingBooking->getStatus()->getValue(),
                    [BookingStatus::APPROVED, BookingStatus::PENDING],
                    true
                )
            ) {
                $bookedPersons += $existingBooking->getPersons()->getValue();
            }
        }

        return ($capacity - $bookedPersons) >= $booking->getPersons()->getValue();
    }

    /**
     * Determine if current booking qualifies as a waiting list booking.
     *
     * @param Service         $service
     * @param Appointment     $appointment
     * @param CustomerBooking $newBooking
     *
     * @return bool  True if booking is legitimate waiting list booking (skip slot check), false otherwise.
     * @throws QueryExecutionException
     */
    public function isAllowedWaitingForAppointmentBooking($service, $appointment, $newBooking): bool
    {
        $waitingCapacity = $this->getAppointmentWaitingListCapacity($service);

        if ($waitingCapacity <= 0) {
            return false; // feature not enabled / no capacity defined
        }

        /** @var BookingStatus|null $appointmentStatus */
        $appointmentStatus = $appointment->getStatus();
        $status = $appointmentStatus ? $appointmentStatus->getValue() : null;

        if (!in_array($status, [BookingStatus::APPROVED, BookingStatus::PENDING], true)) {
            return false;
        }

        /** @var SettingsService $settingsDS */
        $settingsDS = $this->container->get('domain.settings.service');

        $bookedPersons = 0;
        $currentWaitingPersons = 0;

        /** @var CustomerBooking $existingBooking */
        foreach ($appointment->getBookings()->getItems() as $existingBooking) {
            $existingStatus = $existingBooking->getStatus()->getValue();
            $existingPersons = $existingBooking->getPersons() ? $existingBooking->getPersons()->getValue() : 1;

            if (in_array($existingStatus, [BookingStatus::APPROVED, BookingStatus::PENDING], true)) {
                $bookedPersons += $existingPersons;
            } elseif ($existingStatus === BookingStatus::WAITING) {
                $currentWaitingPersons += $existingPersons;
            }
        }

        $newPersons = $newBooking->getPersons() ? $newBooking->getPersons()->getValue() : 1;

        /** @var IntegerValue|null $serviceMaxCapacity */
        $serviceMaxCapacity = $service->getMaxCapacity();
        $maxCapacity = $serviceMaxCapacity ? $serviceMaxCapacity->getValue() : 0;

        /** @var BooleanValueObject|null $appointmentIsFull */
        $appointmentIsFull = $appointment->isFull();
        $hasCapacity =
            ($bookedPersons + $newPersons) <= $maxCapacity &&
            !($appointmentIsFull && $appointmentIsFull->getValue());

        $bookIfPending = (bool)$settingsDS->getSetting('appointments', 'allowBookingIfPending');

        $isRegularSlotAvailable =
            ($status === BookingStatus::APPROVED && $hasCapacity) ||
            ($status === BookingStatus::PENDING && ($bookIfPending || $hasCapacity));

        if ($isRegularSlotAvailable) {
            return false;
        }

        return ($currentWaitingPersons + $newPersons) <= $waitingCapacity;
    }

    /**
     * @param Service $service
     *
     * @return bool
     */
    public function isWaitingListEnabledForService(Service $service): bool
    {
        return $this->getAppointmentWaitingListCapacity($service) > 0;
    }

    public function hasAppointmentWaitingListCapacity(Service $service, Appointment $appointment): bool
    {
        $waitingPersons = 0;

        /** @var CustomerBooking $booking */
        foreach ($appointment->getBookings()->getItems() as $booking) {
            if ($booking->getStatus()->getValue() === BookingStatus::WAITING) {
                $waitingPersons += $booking->getPersons()->getValue();
            }
        }

        return $waitingPersons <= $this->getAppointmentWaitingListCapacity($service);
    }

    /**
     * @param Service $service
     *
     * @return int
     */
    public function getAppointmentWaitingListCapacity(Service $service): int
    {
        /** @var SettingsService $settingsDS */
        $settingsDS = $this->container->get('domain.settings.service');

        // Extract waiting list settings from service settings JSON
        $rawSettings = null;

        if ($service->getSettings()) {
            $rawSettings = $service->getSettings()->getValue() ?? $service->getSettings();
        }

        $decoded = [];
        if (is_string($rawSettings)) {
            $decoded = json_decode($rawSettings, true) ?: [];
        } elseif (is_array($rawSettings)) {
            $decoded = $rawSettings;
        }

        $waitingSettings = $decoded['waitingList'] ?? [];

        if (empty($waitingSettings['enabled']) || !$settingsDS->isFeatureEnabled('waitingListAppointments')) {
            return 0;
        }

        return isset($waitingSettings['maxCapacity']) ? max(0, (int)$waitingSettings['maxCapacity']) : 0;
    }

    /**
     * @param Event                $reservation
     * @param CustomerBooking|null $newBooking
     *
     * @return boolean
     */
    public function isAllowedWaitingForEventBooking($reservation, $newBooking): bool
    {
        $hasWaitingList = false;

        $eventSettings = $reservation->getSettings() ? json_decode($reservation->getSettings()->getValue(), true) : null;

        /** @var SettingsService $settingsDS */
        $settingsDS = $this->container->get('domain.settings.service');

        if (
            $settingsDS->isFeatureEnabled('waitingList') && $eventSettings && !empty($eventSettings['waitingList']) &&
            $eventSettings['waitingList']['enabled']
        ) {
            $waitingCustomers = 0;

            $ticketsWaitingPersons = [];

            if (!$reservation->getBookings()->length()) {
                if ($reservation->getCustomPricing()->getValue()) {
                    /** @var EventTicket $ticket */
                    foreach ($reservation->getCustomTickets()->getItems() as $ticket) {
                        $ticketsWaitingPersons[$ticket->getId()->getValue()] =
                            $ticket->getWaiting() ? $ticket->getWaiting()->getValue() : 0;

                        $waitingCustomers += $ticket->getWaiting() ? $ticket->getWaiting()->getValue() : 0;
                    }
                } else {
                    $waitingCustomers += $reservation->getSpotsWaiting() ? $reservation->getSpotsWaiting()->getValue() : 0;
                }
            }

            /** @var CustomerBooking $booking */
            foreach ($reservation->getBookings()->getItems() as $booking) {
                if ($booking->getStatus()->getValue() === BookingStatus::WAITING) {
                    if ($reservation->getCustomPricing()->getValue()) {
                        /** @var CustomerBookingEventTicket $item */
                        foreach ($booking->getTicketsBooking()->getItems() as $item) {
                            $waitingCustomers += $item->getPersons()->getValue();

                            $bookedTicketId = $item->getEventTicketId()->getValue();

                            if (!array_key_exists($bookedTicketId, $ticketsWaitingPersons)) {
                                $ticketsWaitingPersons[$bookedTicketId] = 0;
                            }

                            $ticketsWaitingPersons[$bookedTicketId] += $item->getPersons()->getValue();
                        }
                    } else {
                        $waitingCustomers += $booking->getPersons()->getValue();
                    }
                }
            }

            $newWaitingPersons = 0;

            if ($newBooking) {
                if ($reservation->getCustomPricing() && $reservation->getCustomPricing()->getValue()) {
                    /** @var CustomerBookingEventTicket $item */
                    foreach ($newBooking->getTicketsBooking()->getItems() as $item) {
                        $newWaitingPersons += $item->getPersons() ? $item->getPersons()->getValue() : 0;
                    }
                } else {
                    $newWaitingPersons = $newBooking->getPersons() ? $newBooking->getPersons()->getValue() : 0;
                }
            }

            $hasSharedWaitingCapacity = (int)($eventSettings['waitingList']['maxCapacity'] ?? 0) >=
                $waitingCustomers + ($newBooking ? $newWaitingPersons : 1);

            if ($newBooking && $reservation->getCustomPricing() && $reservation->getCustomPricing()->getValue()) {
                if (!$reservation->getMaxCustomCapacity()) {
                    $hasWaitingList = true;
                    $hasSelectedTickets = false;

                    /** @var CustomerBookingEventTicket $item */
                    foreach ($newBooking->getTicketsBooking()->getItems() as $item) {
                        $personsValue = $item->getPersons() ? $item->getPersons()->getValue() : 0;

                        if (!$personsValue) {
                            continue;
                        }

                        $hasSelectedTickets = true;

                        $eventTicketId = $item->getEventTicketId()->getValue();

                        /** @var EventTicket $ticketData */
                        $ticketData = $reservation->getCustomTickets()->getItem($eventTicketId);

                        $waitingListSpots = $ticketData->getWaitingListSpots() ? $ticketData->getWaitingListSpots()->getValue() : 0;
                        $waitingValue = !empty($ticketsWaitingPersons[$eventTicketId]) ?
                            $ticketsWaitingPersons[$eventTicketId] : 0;

                        if ($waitingListSpots < ($personsValue + $waitingValue)) {
                            $hasWaitingList = false;

                            break;
                        }
                    }

                    if (!$hasSelectedTickets) {
                        $hasWaitingList = false;
                    }
                } else {
                    $hasWaitingList = $hasSharedWaitingCapacity;
                }
            } else {
                $hasWaitingList = $hasSharedWaitingCapacity;
            }

            $eventSettings['waitingList']['peopleWaiting'] = $waitingCustomers;

            $reservation->setSettings(new Json(json_encode($eventSettings)));
        }

        return $hasWaitingList;
    }

    /**
     * Waiting-list joinability for an event (parity with frontend useWaitingListAvailability).
     *
     * Uses EventApplicationService::getEventInfo() occupancy fields (`full`, `closed`, `waiting`)
     * plus event waiting-list settings.
     *
     * @param Event      $event
     * @param array|null $info Result of getEventInfo(); computed when omitted.
     *
     * @return array{
     *     available: bool,
     *     maxCapacity: int,
     *     peopleWaiting: int,
     *     spotsLeft: int,
     *     maxExtraPeople: int|null
     * }|null Null when waiting list feature/settings are unavailable.
     *
     * @throws InvalidArgumentException
     */
    public function getEventWaitingListAvailability($event, $info = null)
    {
        /** @var SettingsService $settingsDS */
        $settingsDS = $this->container->get('domain.settings.service');

        if (!$settingsDS->isFeatureEnabled('waitingList')) {
            return null;
        }

        $eventSettings = $event->getSettings() && $event->getSettings()->getValue()
            ? json_decode($event->getSettings()->getValue(), true)
            : null;

        if (!is_array($eventSettings) || empty($eventSettings['waitingList']['enabled'])) {
            return null;
        }

        if ($info === null) {
            /** @var EventApplicationService $eventApplicationService */
            $eventApplicationService = $this->container->get('application.booking.event.service');
            $info = $eventApplicationService->getEventInfo($event, true);
        }

        $waitingList = $eventSettings['waitingList'];
        $peopleWaiting = isset($info['waiting']) ? (int) $info['waiting'] : 0;
        $maxCapacity = isset($waitingList['maxCapacity']) ? (int) $waitingList['maxCapacity'] : 0;
        $maxExtraPeople = null;

        if (!empty($waitingList['maxExtraPeopleEnabled']) && isset($waitingList['maxExtraPeople'])) {
            $maxExtraPeople = (int) $waitingList['maxExtraPeople'];
        }

        $capacityRule = false;
        $waitingAlreadyStarted = 0;

        if ($event->getCustomPricing() && $event->getCustomPricing()->getValue()) {
            $capacityRulePerTicket = [];
            $maxCustomCapacity = $event->getMaxCustomCapacity() && $event->getMaxCustomCapacity()->getValue();
            $ticketWaitingCapacity = 0;

            /** @var EventTicket $ticket */
            foreach ($event->getCustomTickets()->getItems() as $ticket) {
                $waiting = $ticket->getWaiting() ? $ticket->getWaiting()->getValue() : 0;
                $waitingAlreadyStarted += $waiting;
                $waitingListSpots = $ticket->getWaitingListSpots() ? $ticket->getWaitingListSpots()->getValue() : 0;
                $ticketWaitingCapacity += $waitingListSpots;

                if (!$maxCustomCapacity) {
                    $capacityRulePerTicket[] = $waitingListSpots > $waiting;
                }
            }

            if (!$maxCustomCapacity) {
                $capacityRule = in_array(true, $capacityRulePerTicket, true);
                $maxCapacity = $ticketWaitingCapacity;
            } else {
                $capacityRule = $maxCapacity > $peopleWaiting;
            }
        } else {
            $capacityRule = $maxCapacity > $peopleWaiting;
            $waitingAlreadyStarted = $peopleWaiting;
        }

        $spotsLeft = max(0, $maxCapacity - $peopleWaiting);
        $available = empty($info['closed'])
            && $capacityRule
            && (!empty($info['full']) || $waitingAlreadyStarted !== 0);

        return [
            'available'      => $available,
            'maxCapacity'    => $maxCapacity,
            'peopleWaiting'  => $peopleWaiting,
            'spotsLeft'      => $spotsLeft,
            'maxExtraPeople' => $maxExtraPeople,
        ];
    }
}
