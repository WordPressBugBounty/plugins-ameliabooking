<?php

/**
 * @copyright © Melograno Ventures. All rights reserved.
 * @licence   See LICENCE.md for license details.
 */

namespace AmeliaBooking\Application\Commands\Calendar;

use AmeliaBooking\Application\Commands\CommandHandler;
use AmeliaBooking\Application\Commands\CommandResult;
use AmeliaBooking\Application\Common\Exceptions\AccessDeniedException;
use AmeliaBooking\Application\Services\Booking\EventApplicationService;
use AmeliaBooking\Application\Services\Calendar\CalendarProviderService;
use AmeliaBooking\Application\Services\Calendar\CalendarExternalIntegrationEventsService;
use AmeliaBooking\Application\Services\User\ProviderApplicationService;
use AmeliaBooking\Domain\Common\Exceptions\InvalidArgumentException;
use AmeliaBooking\Domain\Entity\Bookable\Service\PackageCustomerService;
use AmeliaBooking\Domain\Entity\Booking\Appointment\Appointment;
use AmeliaBooking\Domain\Entity\Booking\Appointment\CustomerBooking;
use AmeliaBooking\Domain\Entity\Booking\Event\Event;
use AmeliaBooking\Domain\Entity\Booking\Event\EventPeriod;
use AmeliaBooking\Domain\Entity\Entities;
use AmeliaBooking\Domain\Entity\Schedule\BlockTime;
use AmeliaBooking\Domain\Entity\User\AbstractUser;
use AmeliaBooking\Domain\Entity\User\Customer;
use AmeliaBooking\Domain\Entity\User\Provider;
use AmeliaBooking\Domain\Entity\Zoom\ZoomMeeting;
use AmeliaBooking\Domain\Services\DateTime\DateTimeService;
use AmeliaBooking\Domain\Services\Settings\SettingsService;
use AmeliaBooking\Domain\ValueObjects\Number\Integer\Id;
use AmeliaBooking\Domain\ValueObjects\String\BookingStatus;
use AmeliaBooking\Domain\ValueObjects\String\Url;
use AmeliaBooking\Infrastructure\Common\Exceptions\QueryExecutionException;
use AmeliaBooking\Infrastructure\Repository\Bookable\Service\ProviderServiceRepository;
use AmeliaBooking\Infrastructure\Repository\Booking\Appointment\AppointmentRepository;
use AmeliaBooking\Infrastructure\WP\Translations\BackendStrings;
use AmeliaVendor\Psr\Container\ContainerExceptionInterface;
use DateInvalidTimeZoneException;
use DateTimeInterface;
use DateTimeZone;

class GetCalendarEventsCommandHandler extends CommandHandler
{
    use CalendarRangeTrait;

    /** @var array<int, array<int, int>> */
    private array $providerServicesCapacity = [];

    /** @var array<int, array<string, mixed>> */
    private array $eventsInfo = [];

    /**
     * @param GetCalendarEventsCommand $command
     * @return CommandResult
     * @throws AccessDeniedException
     * @throws QueryExecutionException
     */
    public function handle(GetCalendarEventsCommand $command): CommandResult
    {
        $result      = new CommandResult();
        $queryParams = $command->getField('queryParams');

        $isMobile = $command->isMobilePage();

        /** @var AbstractUser $currentUser */
        $currentUser = $command->authorize();
        $currentUserType = $currentUser->getType();

        $canReadAppointments = $command->getPermissionService()->userCanRead($currentUser, Entities::APPOINTMENTS);
        $canReadEvents       = $command->getPermissionService()->userCanRead($currentUser, Entities::EVENTS);

        if (!$canReadAppointments && !$canReadEvents) {
            throw new AccessDeniedException('You are not allowed to read calendar events.');
        }

        $unreadableEntities = array_merge(
            $canReadAppointments ? [] : [Entities::APPOINTMENTS],
            $canReadEvents ? [] : [Entities::EVENTS]
        );

        if ($unreadableEntities && isset($queryParams['entitiesToShow'])) {
            $queryParams['entitiesToShow'] = array_values(
                array_diff((array)$queryParams['entitiesToShow'], $unreadableEntities)
            );
        }

        $timeZone = '';

        if ($currentUserType === Entities::CUSTOMER) {
            if (!$currentUser->getId()) {
                throw new AccessDeniedException('You are not allowed to read calendar events.');
            }

            $queryParams['customers'] = [$currentUser->getId()->getValue()];
        }

        if (!empty($queryParams['customers'])) {
            $queryParams['customersOrBookers'] = (array)$queryParams['customers'];

            unset($queryParams['customers']);
        }

        if ($currentUserType === Entities::PROVIDER) {
            if (!$currentUser->getId()) {
                throw new AccessDeniedException('You are not allowed to read calendar events.');
            }

            $queryParams['providers'] = [$currentUser->getId()->getValue()];

            /** @var ProviderApplicationService $providerAS */
            $providerAS = $this->container->get('application.user.provider.service');
            $timeZone = $providerAS->getUserTimeZone($currentUser);
        }

        $dates = $this->getCalendarRange($queryParams, $timeZone);

        if ($dates === null) {
            return $this->getInvalidParametersResult('Invalid calendar range');
        }

        $queryParams['dates'] = $dates;

        /** @var CalendarProviderService $calendarProviderService */
        $calendarProviderService = $this->container->get('application.calendar.provider.service');
        $resourceTimeGridProviderIds = (($queryParams['view'] ?? '') === 'resourceTimeGridDay')
            ? $calendarProviderService->getVisibleProviderIds($queryParams)
            : [];

        $sortedItems = array_merge(
            $this->getAppointments($queryParams, $timeZone),
            $this->getEvents($queryParams, $timeZone, $isMobile),
            $this->getBlockTimes($queryParams, $timeZone, $currentUserType)
        );

        /** @var CalendarExternalIntegrationEventsService $externalCalendarService */
        $externalCalendarService = new CalendarExternalIntegrationEventsService($this->container);

        $sortedItems = array_merge(
            $sortedItems,
            $externalCalendarService->collect($queryParams, $timeZone, $currentUser)
        );

        usort($sortedItems, function ($a, $b) {
            return $this->getExternalCalendarEventStart($a) <=> $this->getExternalCalendarEventStart($b);
        });

        $maxNumberOfEvents = $queryParams['view'] === 'dayGridMonth' ? 4
            : (in_array($queryParams['view'], ['dayGridMonthSevenDays', 'dayGridMonthMobile']) ? 2 : PHP_INT_MAX);

        $filledDays = [];

        foreach ($sortedItems as $item) {
            $isAppointment = $item instanceof Appointment;
            $isBlockTime = $item instanceof BlockTime;

            $isExternalCalendarRow = is_array($item) && isset($item['type']) && is_string($item['type'])
                && strpos($item['type'], 'external') === 0;

            $itemStartDate = $isAppointment ? $item->getBookingStart()->getValue()->format('Y-m-d')
                : ($isBlockTime ? $item->getStartDate()->getValue()->format('Y-m-d')
                    : ($isExternalCalendarRow ? substr((string)$item['startWithoutBuffer'], 0, 10)
                        : $item['eventPeriod']->getPeriodStart()->getValue()->format('Y-m-d')));

            if (!isset($filledDays[$itemStartDate])) {
                $filledDays[$itemStartDate] = ['events' => [], 'count' => 0, 'more' => 0];
            }

            if ($filledDays[$itemStartDate]['count'] >= $maxNumberOfEvents) {
                $filledDays[$itemStartDate]['more']++;
                $this->processEventDates($filledDays, $item, 'more', $isMobile);
                continue;
            }

            if ($isAppointment) {
                $filledDays[$itemStartDate]['events'][] = $isMobile
                    ? $this->mobileAppointmentFormatter($item, $currentUser, $queryParams)
                    : $this->appointmentFormatter($item, $currentUser, $queryParams, $item->getBookings()->toArray());
            } elseif ($isBlockTime) {
                $filledDays[$itemStartDate]['events'][] = $this->blockTimeFormatter(
                    $item,
                    $currentUserType,
                    $queryParams,
                    $resourceTimeGridProviderIds
                );
            } elseif ($isExternalCalendarRow) {
                $filledDays[$itemStartDate]['events'][] = $this->externalCalendarIntegrationFormatter($item, $queryParams);
            } else {
                $filledDays[$itemStartDate]['events'][] = $isMobile
                    ? $this->mobileEventFormatter($item['event'], $item['eventPeriod'], $queryParams)
                    : $this->eventFormatter($item['event'], $item['eventPeriod'], $queryParams);
            }

            $filledDays[$itemStartDate]['count']++;
            $this->processEventDates($filledDays, $item, 'count', $isMobile);
        }


        $result->setData(['events' => $filledDays]);

        return $result;
    }

    /**
     * @param array $filledDays
     * @param array|Appointment|BlockTime $item
     * @param string $counterKey
     * @param bool $isMobile
     * @return void
     */
    private function processEventDates(array &$filledDays, $item, string $counterKey, bool $isMobile): void
    {
        if ($item instanceof Appointment) {
            return;
        }

        if (is_array($item) && isset($item['type']) && is_string($item['type']) && strpos($item['type'], 'external') === 0) {
            return;
        }

        $endsAtMidnight = $isMobile && $this->endsAtMidnight($item);

        if ($item instanceof BlockTime) {
            $startDate = $item->getStartDate()->getValue()->setTime(0, 0, 0);
            $endDate   = $item->getEndDate()->getValue()->setTime(23, 59, 59);
        } else {
            $startDate = $item['eventPeriod']->getPeriodStart()->getValue()->setTime(0, 0, 0);
            $endDate   = $item['eventPeriod']->getPeriodEnd()->getValue()->setTime(23, 59, 59);
        }

        if ($endsAtMidnight) {
            $endDate = (clone $endDate)->modify('-1 day');
        }

        for ($date = (clone $startDate)->modify('+1 day'); $date <= $endDate; $date->modify('+1 day')) {
            $formattedDate = $date->format('Y-m-d');
            if (!isset($filledDays[$formattedDate])) {
                $filledDays[$formattedDate] = ['events' => [], 'count' => 0, 'more' => 0];
            }
            $filledDays[$formattedDate][$counterKey]++;
        }
    }

    /**
     * @param array<string, mixed>|BlockTime $item
     */
    private function endsAtMidnight($item): bool
    {
        $start = $item instanceof BlockTime
            ? $item->getStartDate()->getValue()
            : $item['eventPeriod']->getPeriodStart()->getValue();

        $end = $item instanceof BlockTime
            ? $item->getEndDate()->getValue()
            : $item['eventPeriod']->getPeriodEnd()->getValue();

        return $end > $start && $end->format('H:i:s') === '00:00:00';
    }

    /**
     * @throws QueryExecutionException
     * @throws DateInvalidTimeZoneException
     */
    private function getAppointments(array $queryParams, string $timeZone): array
    {
        if (!isset($queryParams['entitiesToShow']) || !in_array('appointments', $queryParams['entitiesToShow']) || !empty($queryParams['events'])) {
            return [];
        }

        /** @var AppointmentRepository $appointmentRepository */
        $appointmentRepository = $this->container->get('domain.booking.appointment.repository');

        $queryParams['statuses'] =
            isset($queryParams['statuses']) && in_array('pendingAppointments', $queryParams['statuses'])
            ? [BookingStatus::APPROVED, BookingStatus::PENDING]
            : [BookingStatus::APPROVED];

        $queryParams['withLocations'] = true;

        $appointments = $appointmentRepository->getFiltered($queryParams);

        if ($timeZone) {
            /** @var Appointment $appointment */
            foreach ($appointments->getItems() as $appointment) {
                $appointment->getBookingStart()->getValue()->setTimezone(new DateTimeZone($timeZone));

                $appointment->getBookingEnd()->getValue()->setTimezone(new DateTimeZone($timeZone));
            }
        }

        return $appointments->getItems();
    }

    /**
     * @throws DateInvalidTimeZoneException
     * @throws InvalidArgumentException
     * @throws ContainerExceptionInterface
     * @throws QueryExecutionException
     */
    private function getEvents(array $queryParams, string $timeZone, bool $isMobile): array
    {
        if (!isset($queryParams['entitiesToShow']) || !in_array('events', $queryParams['entitiesToShow']) || !empty($queryParams['services'])) {
            return [];
        }

        $eventPeriods = [];

        /** @var EventApplicationService $eventAS */
        $eventAS = $this->container->get('application.booking.event.service');

        if (!empty($queryParams['events'])) {
            $queryParams['id'] = $queryParams['events'];
        }

        $events = $eventAS->getEventsByCriteria(
            $queryParams,
            [
                'fetchEventsPeriods'   => true,
                'fetchEventsLocation'  => true,
                'fetchEventsOrganizer' => true,
                'fetchEventsTickets'   => $isMobile,
                'fetchOccupancy'       => $isMobile,
                // the employees view places an event in the column of each employee added to it
                'fetchEventsProviders' => ($queryParams['view'] ?? '') === 'resourceTimeGridDay',
            ],
            -1
        );

        if ($timeZone) {
            /** @var Event $event */
            foreach ($events->getItems() as $event) {
                /** @var EventPeriod $period */
                foreach ($event->getPeriods()->getItems() as $period) {
                    $period->getPeriodStart()->getValue()->setTimezone(new DateTimeZone($timeZone));

                    $period->getPeriodEnd()->getValue()->setTimezone(new DateTimeZone($timeZone));
                }
            }
        }

        /** @var Event $event */
        foreach ($events->getItems() as $event) {
            /** @var EventPeriod $eventPeriod */
            foreach ($event->getPeriods()->getItems() as $eventPeriod) {
                $eventPeriods[] = ['event' => $event, 'eventPeriod' => $eventPeriod];
            }
        }

        return $eventPeriods;
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws DateInvalidTimeZoneException
     */
    private function getBlockTimes(array $queryParams, string $timeZone, string $currentUserType): array
    {
        if ($currentUserType === Entities::CUSTOMER) {
            return [];
        }

        $dayOffRepository = $this->container->get('domain.schedule.dayOff.repository');

        $queryParams['type'] = 'blockTime';

        $blockTimes = $dayOffRepository->getFiltered($queryParams);

        if ($timeZone) {
            /** @var BlockTime $blockTime */
            foreach ($blockTimes->getItems() as $blockTime) {
                $blockTime->getStartDate()->getValue()->setTimezone(new DateTimeZone($timeZone));

                $blockTime->getEndDate()->getValue()->setTimezone(new DateTimeZone($timeZone));
            }
        }

        return $blockTimes->getItems();
    }

    /**
     * @param array $row
     * @param array $queryParams
     *
     * @return array<string, mixed>
     */
    private function externalCalendarIntegrationFormatter(array $row, array $queryParams): array
    {
        $periodStartDate = DateTimeService::getCustomDateTimeObject($row['startWithoutBuffer']);
        $periodEndDate   = DateTimeService::getCustomDateTimeObject($row['endWithoutBuffer']);

        $event = $row;
        $event['startWithoutBuffer'] = $periodStartDate->format('Y-m-d H:i:s');
        $event['endWithoutBuffer'] = $periodEndDate->format('Y-m-d H:i:s');

        if (in_array($queryParams['view'], ['dayGridMonthSevenDays', 'dayGridMonth', 'dayGridMonthMobile'], true)) {
            $event['start'] = $periodStartDate->format('Y-m-d');
            $event['end']   = (clone $periodEndDate)->modify('+1 day')->format('Y-m-d');
        } else {
            $event['start'] = $periodStartDate->format('Y-m-d H:i:s');
            $event['end']   = $periodEndDate->format('Y-m-d H:i:s');
        }

        return $event;
    }

    /**
     * @param array|Appointment|BlockTime $item
     *
     * @return DateTimeInterface
     */
    private function getExternalCalendarEventStart($item): DateTimeInterface
    {
        if ($item instanceof Appointment) {
            return $item->getBookingStart()->getValue();
        }

        if ($item instanceof BlockTime) {
            return $item->getStartDate()->getValue();
        }

        if (is_array($item) && isset($item['type']) && is_string($item['type']) && strpos($item['type'], 'external') === 0) {
            return DateTimeService::getCustomDateTimeObject($item['startWithoutBuffer']);
        }

        return $item['eventPeriod']->getPeriodStart()->getValue();
    }

    /**
     * @param array<int|string, mixed> $bookings
     */
    private function appointmentFormatter(
        Appointment $appointment,
        AbstractUser $currentUser,
        array $queryParams,
        array $bookings
    ): array {
        /** @var SettingsService $settingsService */
        $settingsService = $this->container->get('domain.settings.service');
        $timeSlotStep    = (int)$settingsService->getSetting('general', 'timeSlotLength');
        $timeSlotStep    = $timeSlotStep > 0 ? $timeSlotStep : 1800;
        $appointmentDurationInSeconds = $appointment->getBookingEnd()->getValue()->getTimestamp() -
            $appointment->getBookingStart()->getValue()->getTimestamp();
        $bufferTimeBefore = $appointment->getService() && $appointment->getService()->getTimeBefore()
            ? $appointment->getService()->getTimeBefore()->getValue()
            : 0;
        $bufferTimeAfter  = $appointment->getService() && $appointment->getService()->getTimeAfter()
            ? $appointment->getService()->getTimeAfter()->getValue()
            : 0;

        $startWithoutBuffer = $appointment->getBookingStart()->getValue();
        $start = (clone($startWithoutBuffer))->modify('-' . $bufferTimeBefore . 'seconds');

        $endWithoutBuffer = $appointment->getBookingEnd()->getValue();
        $end = (clone($endWithoutBuffer))->modify($bufferTimeAfter . 'seconds');

        $event = [
            'uuid'                    => $appointment->getId()->getValue(),
            'id'                      => $appointment->getId()->getValue(),
            'bookings'                => $bookings,
            'serviceName'             => $appointment->getService()->getName()->getValue(),
            'employeeName'            => $appointment->getProvider()->getFullName(),
            'locationName'            => $appointment->getLocation() ? $appointment->getLocation()->getName()->getValue() : '',
            'start'                   => $start->format('Y-m-d H:i:s'),
            'end'                     => $end->format('Y-m-d H:i:s'),
            'startWithoutBuffer'      => $startWithoutBuffer->format('Y-m-d H:i:s'),
            'endWithoutBuffer'        => $endWithoutBuffer->format('Y-m-d H:i:s'),
            'mainColor'               => $appointment->getService()->getColor()->getValue(),
            'numberOfSlots'           => $appointmentDurationInSeconds / $timeSlotStep,
            'serviceId'               => $appointment->getService()->getId()->getValue(),
            'employeeId'              => $appointment->getProvider()->getId()->getValue(),
            'locationId'              => $appointment->getLocation() ? $appointment->getLocation()->getId()->getValue() : null,
            'bufferTimeBefore'        => $bufferTimeBefore,
            'bufferTimeAfter'         => $bufferTimeAfter,
            'timeZone'                => $start->getTimeZone()->getName(),
            'notes'                   => $currentUser->getType() !== Entities::CUSTOMER && $appointment->getInternalNotes()
                ? $appointment->getInternalNotes()->getValue()
                : '',
            'integrationCalendarType' => false,
            'type'                    => $appointment->getBookings()->length() === 1
                ? 'singleAppointment'
                : 'groupAppointment',
            'editable'                => $currentUser->getType() === Entities::CUSTOMER
                ? $settingsService->getSetting('roles', 'allowCustomerReschedule')
                : (
                    $currentUser->getType() === Entities::PROVIDER ?
                        $settingsService->getSetting('roles', 'allowWriteAppointments')
                        : true
                ),
        ];

        if (($queryParams['view'] ?? '') === 'resourceTimeGridDay') {
            $event['resourceId'] = $appointment->getProvider()->getId()->getValue();
        }

        return $event;
    }

    /**
     * @param array<string, mixed> $queryParams
     *
     * @return array<string, mixed>
     */
    private function mobileAppointmentFormatter(Appointment $appointment, AbstractUser $currentUser, array $queryParams): array
    {
        /** @var Id|null $parentId */
        $parentId = $appointment->getParentId();

        return array_merge(
            $this->appointmentFormatter($appointment, $currentUser, $queryParams, $this->getMobileBookings($appointment)),
            [
                'status'         => $appointment->getStatus()->getValue(),
                'bookedPersons'  => $this->getBookedPersons($appointment),
                'parentId'       => $parentId ? $parentId->getValue() : null,
                'onlineMeetings' => $this->getOnlineMeetings(
                    $appointment->getZoomMeeting(),
                    $appointment->getGoogleMeetUrl(),
                    $appointment->getMicrosoftTeamsUrl(),
                    $appointment->getLessonSpace()
                ),
                'maxCapacity'    => $this->getAppointmentMaxCapacity($appointment),
            ]
        );
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function getMobileBookings(Appointment $appointment): array
    {
        $bookings = [];

        /** @var CustomerBooking $booking */
        foreach ($appointment->getBookings()->getItems() as $booking) {
            /** @var PackageCustomerService|null $packageCustomerService */
            $packageCustomerService = $booking->getPackageCustomerService();

            /** @var Customer|null $customer */
            $customer = $booking->getCustomer();

            $bookings[] = [
                'id'                       => $booking->getId()->getValue(),
                'customerId'               => $booking->getCustomerId()->getValue(),
                'status'                   => $booking->getStatus()->getValue(),
                'persons'                  => $booking->getPersons() ? $booking->getPersons()->getValue() : 1,
                'packageCustomerServiceId' => $packageCustomerService ? $packageCustomerService->getId()->getValue() : null,
                'customer'                 => $customer ? [
                    'id'        => $customer->getId()->getValue(),
                    'firstName' => $customer->getFirstName()->getValue(),
                    'lastName'  => $customer->getLastName()->getValue(),
                ] : null,
                'bookedById'               => $booking->getBookedById() ? $booking->getBookedById()->getValue() : null,
                'bookedBy'                 => $booking->getBookedByData(),
            ];
        }

        return $bookings;
    }

    private function getBookedPersons(Appointment $appointment): int
    {
        $bookedPersons = 0;

        /** @var CustomerBooking $booking */
        foreach ($appointment->getBookings()->getItems() as $booking) {
            if (in_array($booking->getStatus()->getValue(), [BookingStatus::APPROVED, BookingStatus::PENDING], true)) {
                $bookedPersons += $booking->getPersons() ? $booking->getPersons()->getValue() : 1;
            }
        }

        return $bookedPersons;
    }

    private function eventFormatter(Event $eventEntity, EventPeriod $eventPeriod, array $queryParams): array
    {
        $periodStartDate = clone $eventPeriod->getPeriodStart()->getValue();
        $periodEndDate   = clone $eventPeriod->getPeriodEnd()->getValue();

        $title = $eventEntity->getName()->getValue();
        if (!empty($queryParams['showEmployeeName'])) {
            $title = $eventEntity->getOrganizer() ? $eventEntity->getOrganizer()->getFullName() : $title;
        }

        $event = [
            'uuid'               => $eventEntity->getId()->getValue(),
            'title'              => $title,
            'mainColor'          => $eventEntity->getColor() ? $eventEntity->getColor()->getValue() : '#1788FB',
            'type'               => 'event',
            'editable'           => false,
            'startWithoutBuffer' => $periodStartDate->format('Y-m-d H:i:s'),
            'endWithoutBuffer'   => $periodEndDate->format('Y-m-d H:i:s'),
            'timeZone'           => $periodStartDate->getTimeZone()->getName(),
            'notes'              => '',
            'locationName'       => $eventEntity->getLocation() ? $eventEntity->getLocation()->getName()->getValue() : '',
            'employeeName'       => $eventEntity->getOrganizer() ? $eventEntity->getOrganizer()->getFullName() : '',
            'onlineMeetings'     => $this->getOnlineMeetings(
                $eventPeriod->getZoomMeeting(),
                $eventPeriod->getGoogleMeetUrl(),
                $eventPeriod->getMicrosoftTeamsUrl(),
                $eventPeriod->getLessonSpace()
            ),
        ];

        if (($queryParams['view'] ?? '') === 'resourceTimeGridDay') {
            // An event belongs in the column of its organizer and of every employee added to it as staff
            $providerIds = $eventEntity->getOrganizer() ? [$eventEntity->getOrganizer()->getId()->getValue()] : [];

            /** @var Provider $provider */
            foreach ($eventEntity->getProviders() ? $eventEntity->getProviders()->getItems() : [] as $provider) {
                $providerIds[] = $provider->getId()->getValue();
            }

            if ($providerIds) {
                $event['resourceIds'] = array_map('strval', array_values(array_unique($providerIds)));
            }
        }

        if (in_array($queryParams['view'], ['dayGridMonthSevenDays', 'dayGridMonth', 'dayGridMonthMobile'])) {
            $event['start'] = $periodStartDate->format('Y-m-d');
            $event['end']   = $periodEndDate->modify('+1 day')->format('Y-m-d');
        } else {
            $event['groupId']    = $eventPeriod->getId()->getValue();
            $event['startRecur'] = $periodStartDate->format('Y-m-d');
            $event['endRecur']   = $periodEndDate->modify('+1 day')->format('Y-m-d');
            $event['startTime']  = $periodStartDate->format('H:i:s');
            $event['endTime']    = $periodEndDate->format('H:i:s') === '00:00:00'
                ? '23:59:59'
                : $periodEndDate->format('H:i:s');
        }

        return $event;
    }

    /**
     * @param array<string, mixed> $queryParams
     *
     * @return array<string, mixed>
     */
    private function mobileEventFormatter(Event $eventEntity, EventPeriod $eventPeriod, array $queryParams): array
    {
        $eventInfo = $this->getEventInfo($eventEntity);

        $event = array_merge(
            $this->eventFormatter($eventEntity, $eventPeriod, $queryParams),
            [
                'id'            => $eventEntity->getId()->getValue(),
                'status'        => $eventInfo['status'],
                'bookedPersons' => $eventInfo['bookedSpots'],
                'maxCapacity'   => $eventInfo['maxCapacity'],
            ]
        );

        if ($this->endsAtMidnight(['eventPeriod' => $eventPeriod])) {
            $event['endRecur'] = $eventPeriod->getPeriodEnd()->getValue()->format('Y-m-d');
        }

        return $event;
    }

    /**
     * @return array<string, mixed>
     */
    private function getEventInfo(Event $event): array
    {
        $eventId = $event->getId()->getValue();

        if (!isset($this->eventsInfo[$eventId])) {
            /** @var EventApplicationService $eventAS */
            $eventAS = $this->container->get('application.booking.event.service');

            $this->eventsInfo[$eventId] = $eventAS->getEventInfo($event);
        }

        return $this->eventsInfo[$eventId];
    }

    private function blockTimeFormatter(
        BlockTime $blockTime,
        string $currentUserType,
        array $queryParams,
        array $resourceTimeGridProviderIds
    ): array {
        $startDate = $blockTime->getStartDate()->getValue();
        $endDate   = $blockTime->getEndDate()->getValue();

        $employeeName = '';

        if ($currentUserType !== Entities::PROVIDER) {
            $employeeName = $blockTime->getUser() ? $blockTime->getUser()->getFullName() : BackendStrings::get('all_employees');
        }

        $event = [
            'uuid'               => $blockTime->getId()->getValue(),
            'id'                 => $blockTime->getId()->getValue(),
            'title'              => $blockTime->getName()->getValue(),
            'type'               => 'blockTime',
            'editable'           => false,
            'start'              => $startDate->format('Y-m-d H:i:s'),
            'end'                => $endDate->format('Y-m-d H:i:s'),
            'startWithoutBuffer' => $startDate->format('Y-m-d H:i:s'),
            'endWithoutBuffer'   => $endDate->format('Y-m-d H:i:s'),
            'timeZone'           => $startDate->getTimezone()->getName(),
            'employeeName'       => $employeeName,
        ];

        if (($queryParams['view'] ?? '') === 'resourceTimeGridDay' && $blockTime->getUser()) {
            $event['resourceId'] = $blockTime->getUser()->getId()->getValue();
        }

        if (
            ($queryParams['view'] ?? '') === 'resourceTimeGridDay' &&
            $blockTime->getUser() === null &&
            $resourceTimeGridProviderIds !== []
        ) {
            $event['resourceIds'] = array_map('strval', $resourceTimeGridProviderIds);
        }

        return $event;
    }

    private function getAppointmentMaxCapacity(Appointment $appointment): int
    {
        $providerId = $appointment->getProvider()->getId()->getValue();

        if (!isset($this->providerServicesCapacity[$providerId])) {
            /** @var ProviderServiceRepository $providerServiceRepository */
            $providerServiceRepository = $this->container->get('domain.bookable.service.providerService.repository');

            $this->providerServicesCapacity[$providerId] = array_column(
                $providerServiceRepository->getAllForEntity($providerId, Entities::EMPLOYEE),
                'maxCapacity',
                'serviceId'
            );
        }

        return $this->providerServicesCapacity[$providerId][$appointment->getService()->getId()->getValue()]
            ?? $appointment->getService()->getMaxCapacity()->getValue();
    }

    /**
     * @return string[]
     */
    private function getOnlineMeetings(
        ?ZoomMeeting $zoomMeeting,
        ?string $googleMeetUrl,
        ?string $microsoftTeamsUrl,
        ?string $lessonSpace
    ): array {
        /** @var Url|null $zoomJoinUrl */
        $zoomJoinUrl = $zoomMeeting ? $zoomMeeting->getJoinUrl() : null;

        return array_keys(
            array_filter(
                [
                    'zoom'           => $zoomJoinUrl && $zoomJoinUrl->getValue(),
                    'googleMeet'     => !empty($googleMeetUrl),
                    'microsoftTeams' => !empty($microsoftTeamsUrl),
                    'lessonSpace'    => !empty($lessonSpace),
                ]
            )
        );
    }
}
