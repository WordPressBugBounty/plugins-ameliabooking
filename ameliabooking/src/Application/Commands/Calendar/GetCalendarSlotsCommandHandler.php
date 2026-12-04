<?php

/**
 * @copyright © Melograno Ventures. All rights reserved.
 * @licence   See LICENCE.md for license details.
 */

namespace AmeliaBooking\Application\Commands\Calendar;

use AmeliaBooking\Application\Commands\CommandHandler;
use AmeliaBooking\Application\Commands\CommandResult;
use AmeliaBooking\Application\Services\Calendar\CalendarProviderService;
use AmeliaBooking\Application\Services\User\ProviderApplicationService;
use AmeliaBooking\Domain\Entity\Entities;
use AmeliaBooking\Domain\Collection\Collection;
use AmeliaBooking\Domain\Common\Exceptions\InvalidArgumentException;
use AmeliaBooking\Domain\Entity\Schedule\DayOff;
use AmeliaBooking\Domain\Entity\Schedule\Period;
use AmeliaBooking\Domain\Entity\Schedule\SpecialDay;
use AmeliaBooking\Domain\Entity\Schedule\WeekDay;
use AmeliaBooking\Domain\Entity\User\AbstractUser;
use AmeliaBooking\Domain\Entity\User\Provider;
use AmeliaBooking\Domain\Services\DateTime\DateTimeService;
use AmeliaBooking\Domain\ValueObjects\DateTime\DateTimeValue;
use AmeliaBooking\Domain\ValueObjects\String\BookingStatus;
use AmeliaVendor\Psr\Container\ContainerExceptionInterface;
use DateInterval;
use DateInvalidTimeZoneException;
use DateMalformedPeriodStringException;
use DatePeriod;
use DateTime;
use DateTimeZone;
use Exception;

class GetCalendarSlotsCommandHandler extends CommandHandler
{
    use CalendarRangeTrait;

    private $timeLimits = ['slotMinTime' => '24:00:00', 'slotMaxTime' => '00:00:00'];
    private $userTimezone;

    /** @var string[] */
    private array $limitDates = [];

    public function handle(GetCalendarSlotsCommand $command): CommandResult
    {
        $result = new CommandResult();

        /** @var CalendarProviderService $calendarProviderService */
        $calendarProviderService = $this->container->get('application.calendar.provider.service');

        $this->userTimezone = DateTimeService::getTimeZone()->getName();

        $queryParams = $command->getField('queryParams');

        $isMobile = $command->isMobilePage();

        /** @var AbstractUser $user */
        $user = $command->authorize();

        if ($user->getType() === AbstractUser::USER_ROLE_PROVIDER) {
            $queryParams['providers'] = [$user->getId()->getValue()];

            /** @var ProviderApplicationService $providerAS */
            $providerAS = $this->container->get('application.user.provider.service');
            $this->userTimezone = $providerAS->getUserTimeZone($user);
        }

        $limitDates = $this->getCalendarRange($queryParams, $this->userTimezone);

        if ($limitDates === null) {
            return $this->getInvalidParametersResult('Invalid calendar range');
        }

        $this->limitDates = $limitDates;

        $allWorkDays = [];
        $resources = [];
        $formattedWorkPeriods = [];
        $isResourceView = ($queryParams['view'] ?? '') === 'resourceTimeGridDay';

        $providers = $calendarProviderService->getVisibleProviders($queryParams);

        foreach ($providers as $provider) {
            $providerWorkDays = $this->getProviderWorkDays($provider, $queryParams);

            if ($isMobile) {
                $providerWorkDays = $this->getRequestedWorkDays($providerWorkDays, $queryParams);
            }

            $this->getTimeLimitsByProvider($queryParams, $providerWorkDays, $provider);

            if (!$isResourceView) {
                $this->mergeProviderWorkDays($allWorkDays, $providerWorkDays);

                continue;
            }

            if (empty($providerWorkDays) || $user->getType() === Entities::CUSTOMER) {
                $this->fillEmptyWorkDays($providerWorkDays, $queryParams);
            }

            $this->processCompanyDaysOff($providerWorkDays, $queryParams);
            $providerFormatted = $this->formatWorkDays($providerWorkDays, $provider->getId()->getValue());
            $formattedWorkPeriods = array_merge($formattedWorkPeriods, $providerFormatted);
            $resources[] = [
                'id'               => $provider->getId()->getValue(),
                'order'            => $provider->getId()->getValue(),
                'title'            => $provider->getFullName(),
                'pictureThumbPath' => $provider->getPicture() ? $provider->getPicture()->getThumbPath() : null,
                'firstName'        => $provider->getFirstName()->getValue(),
                'lastName'         => $provider->getLastName()->getValue(),
            ];
        }

        if (!$isResourceView) {
            if (empty($allWorkDays) || $user->getType() === Entities::CUSTOMER) {
                $this->fillEmptyWorkDays($allWorkDays, $queryParams);
            }

            $this->processCompanyDaysOff($allWorkDays, $queryParams);

            if ($isMobile) {
                $allWorkDays = $this->getRequestedWorkDays($allWorkDays, $queryParams);
            }

            $formattedWorkPeriods = $this->formatWorkDays($allWorkDays);
        }

        $this->getTimeLimitsFromAppointmentsAndEvents($queryParams);

        $result->setData([
            'workPeriods' => $formattedWorkPeriods,
            'slotMinTime' => $this->timeLimits['slotMinTime'],
            'slotMaxTime' => $this->timeLimits['slotMaxTime'],
            'resources'   => $resources,
            'now' => $isMobile
                ? DateTimeService::getNowDateTimeObject()->setTimezone(new DateTimeZone($this->userTimezone))->format('Y-m-d H:i:s')
                : DateTimeService::getNowDateTime()
        ]);

        return $result;
    }

    /**
     * @throws DateMalformedPeriodStringException
     */
    private function fillEmptyWorkDays(array &$allWorkDays, array $queryParams): void
    {
        if ($this->timeLimits['slotMinTime'] === '24:00:00' && $this->timeLimits['slotMaxTime'] === '00:00:00') {
            [$this->timeLimits['slotMinTime'], $this->timeLimits['slotMaxTime']] = $this->getLimitsFromCompanyWorkHours();
        }

        if ($this->timeLimits['slotMinTime'] === '24:00:00' && $this->timeLimits['slotMaxTime'] === '00:00:00') {
            [$this->timeLimits['slotMinTime'], $this->timeLimits['slotMaxTime']] = ['09:00:00', '17:00:00'];
        }

        $calendarStartDate = DateTime::createFromFormat('Y-m-d', $queryParams['calendarStartDate']);
        $calendarEndDate = DateTime::createFromFormat('Y-m-d', $queryParams['calendarEndDate']);

        $datePeriod = new DatePeriod($calendarStartDate, new DateInterval('P1D'), $calendarEndDate);

        foreach ($datePeriod as $date) {
            $dateString = $date->format('Y-m-d');
            $allWorkDays[$dateString] = ['groupId' => 'notWorkHours', 'periods' => []];
        }
    }

    /**
     * @throws DateMalformedPeriodStringException
     * @throws InvalidArgumentException
     * @throws Exception
     */
    private function getProviderWorkDays(Provider $provider, array $queryParams): array
    {
        $providerTimeZone = $provider->getTimezone() ? $provider->getTimezone()->getValue() : DateTimeService::getTimeZone()->getName();

        $employeeDays = [];
        $startDate = (new DateTime($queryParams['calendarStartDate'], new DateTimeZone($this->userTimezone)))->modify('-1 day');
        $endDate = (new DateTime($queryParams['calendarEndDate'], new DateTimeZone($this->userTimezone)))->modify('+1 day');

        $datePeriod = new DatePeriod($startDate, new DateInterval('P1D'), $endDate);

        $weekDays = $provider->getWeekDayList()->getItems();
        $specialDays = $provider->getSpecialDayList()->getItems();
        $daysOff = $provider->getDayOffList()->getItems();

        foreach ($datePeriod as $date) {
            $dateString = $date->format('Y-m-d');
            $weekDay = $this->findMatchingDay($weekDays, $date->format('N'));

            $specialDay = $this->findMatchingSpecialDay($specialDays, $date);

            if ($specialDay) {
                $this->mapPeriods(
                    $employeeDays,
                    $specialDay->getPeriodList()->getItems(),
                    $dateString,
                    $providerTimeZone,
                    $this->userTimezone,
                );

                continue;
            }

            $this->mapPeriods(
                $employeeDays,
                $weekDay ? $weekDay->getPeriodList()->getItems() : [],
                $dateString,
                $providerTimeZone,
                $this->userTimezone,
            );

            $dayOff = $this->findMatchingDayOff($daysOff, $date);
            if ($dayOff) {
                $this->mapPeriods(
                    $employeeDays,
                    [
                        new Period(
                            new DateTimeValue(\DateTime::createFromFormat('H:i:s', '00:00:00')),
                            new DateTimeValue(\DateTime::createFromFormat('H:i:s', '00:00:00')),
                            new Collection(),
                            new Collection()
                        )
                    ],
                    $dateString,
                    $providerTimeZone,
                    $this->userTimezone,
                    'dayOff'
                );
            }
        }

        return $employeeDays;
    }

    private function findMatchingDay(array $weekDays, int $dateDayIndex): ?WeekDay
    {
        foreach ($weekDays as $weekDay) {
            if ($weekDay->getDayIndex()->getValue() === $dateDayIndex) {
                return $weekDay;
            }
        }

        return null;
    }

    private function findMatchingSpecialDay(array $specialDays, DateTime $date): ?SpecialDay
    {
        $dateString = $date->format('Y-m-d');

        foreach ($specialDays as $specialDay) {
            if (
                $dateString >= $specialDay->getStartDate()->getValue()->format('Y-m-d') &&
                $dateString <= $specialDay->getEndDate()->getValue()->format('Y-m-d')
            ) {
                return $specialDay;
            }
        }

        return null;
    }

    private function findMatchingDayOff(array $daysOff, DateTime $date): ?DayOff
    {
        $dateString = $date->format('Y-m-d');

        foreach ($daysOff as $dayOff) {
            if (
                $dateString >= $dayOff->getStartDate()->getValue()->format('Y-m-d') &&
                $dateString <= $dayOff->getEndDate()->getValue()->format('Y-m-d')
            ) {
                return $dayOff;
            }
        }

        return null;
    }

    /**
     * @throws Exception
     */
    private function mapPeriods(
        array &$employeeDays,
        array $periods,
        string $dateString,
        string $providerTimeZone,
        string $currentUserTimeZone,
        string $groupId = 'workHours'
    ): void {
        if (!isset($employeeDays[$dateString])) {
            $employeeDays[$dateString] = [
                'groupId' => 'workHours',
                'periods' => []
            ];
        }

        foreach ($periods as $period) {
            $startDateTime = $this->convertWorkPeriods(
                new DateTime($dateString . $period->getStartTime()->getValue()->format('H:i:s')),
                $providerTimeZone,
                $currentUserTimeZone
            );

            $endDateString = $dateString;
            $endTimeString = $period->getEndTime()->getValue()->format('H:i:s');
            if ($endTimeString === '00:00:00') {
                $endDateString = (new DateTime($dateString))->modify('+1 day')->format('Y-m-d');
            }

            $endDateTime = $this->convertWorkPeriods(
                new DateTime($endDateString . $endTimeString),
                $providerTimeZone,
                $currentUserTimeZone
            );

            $startDate = $startDateTime->format('Y-m-d');
            $startTime = $startDateTime->format('H:i:s');
            $endDate = $endDateTime->format('Y-m-d');
            $endTime = $endDateTime->format('H:i:s');

            if ($startDate === $endDate && $startDate !== $dateString) {
                if (!isset($employeeDays[$startDate])) {
                    $employeeDays[$startDate] = [
                        'groupId' => 'workHours',
                        'periods' => []
                    ];
                }

                $this->addOrReplacePeriod($employeeDays[$startDate]['periods'], $groupId, $startTime, $endTime);

                continue;
            }

            if ($startDate !== $dateString || $endDate !== $dateString) {
                if (!isset($employeeDays[$startDate])) {
                    $employeeDays[$startDate] = [
                        'groupId' => 'workHours',
                        'periods' => []
                    ];
                }

                if (!isset($employeeDays[$endDate])) {
                    $employeeDays[$endDate] = [
                        'groupId' => 'workHours',
                        'periods' => []
                    ];
                }

                $this->addOrReplacePeriod($employeeDays[$startDate]['periods'], $groupId, $startTime, '24:00:00');
                $this->addOrReplacePeriod($employeeDays[$endDate]['periods'], $groupId, '00:00:00', $endTime);

                continue;
            }

            $normalizedEndTime = $endTime === '00:00:00' ? '24:00:00' : $endTime;
            $this->addOrReplacePeriod($employeeDays[$dateString]['periods'], $groupId, $startTime, $normalizedEndTime);
        }
    }

    /**
     * @throws Exception
     */
    private function addOrReplacePeriod(array &$periods, string $groupId, string $startTime, string $endTime): void
    {
        if ($groupId === 'dayOff') {
            $remainingPeriods = [];

            foreach ($periods as $existingPeriod) {
                if ($existingPeriod['end'] <= $startTime || $existingPeriod['start'] >= $endTime) {
                    $remainingPeriods[] = $existingPeriod;

                    continue;
                }

                if ($existingPeriod['start'] < $startTime) {
                    $remainingPeriods[] = array_merge($existingPeriod, ['end' => $startTime]);
                }

                if ($existingPeriod['end'] > $endTime) {
                    $remainingPeriods[] = array_merge($existingPeriod, ['start' => $endTime]);
                }
            }

            $periods = $remainingPeriods;
        }

        if (new DateTime($startTime) < new DateTime($endTime)) {
            $periods[] = ['groupId' => $groupId, 'start' => $startTime, 'end' => $endTime];
        }
    }

    private function mergeProviderWorkDays(array &$allWorkDays, array $providerWorkDays): void
    {
        foreach ($providerWorkDays as $date => $info) {
            if (!isset($allWorkDays[$date])) {
                $allWorkDays[$date] = [
                    'groupId' => $info['groupId'],
                    'periods' => []
                ];
            }

            foreach ($info['periods'] as $period) {
                $merged = false;

                foreach ($allWorkDays[$date]['periods'] as &$existingPeriod) {
                    if (
                        $period['groupId'] === $existingPeriod['groupId'] &&
                        $period['start'] <= $existingPeriod['end'] &&
                        $period['end'] >= $existingPeriod['start']
                    ) {
                        $existingPeriod['start'] = min($existingPeriod['start'], $period['start']);
                        $existingPeriod['end'] = max($existingPeriod['end'], $period['end']);
                        $merged = true;
                    }
                }

                if (!$merged) {
                    $allWorkDays[$date]['periods'][] = $period;
                }
            }
        }
    }

    private function formatWorkDays(array $allWorkDays, ?int $resourceId = null): array
    {
        $formattedPeriods = [];

        foreach ($allWorkDays as $date => $info) {
            $periods = $info['periods'];
            if (empty($periods)) {
                $formattedPeriods[] = $this->createPeriod($date, $date, 'notWorkHours', 'not-work-hours', $resourceId);
                continue;
            }

            usort($periods, fn($a, $b) => $a['start'] <=> $b['start']);

            foreach ($periods as $i => $period) {
                $start = "{$date}T{$period['start']}";
                $end = "{$date}T{$period['end']}";

                if ($i === 0 && $period['start'] !== '00:00:00') {
                    $formattedPeriods[] = $this->createPeriod("{$date}T00:00:00", $start, 'notWorkHours', 'not-work-hours', $resourceId);
                }

                if ($period['groupId'] === 'dayOff') {
                    $formattedPeriods[] = $this->createPeriod($start, $end, 'dayOff', 'day-off', $resourceId);
                } else {
                    $formattedPeriods[] = $this->createPeriod($start, $end, 'workHours', 'work-hours', $resourceId);
                }

                if (isset($periods[$i + 1]) && $period['end'] !== $periods[$i + 1]['start']) {
                    $formattedPeriods[] = $this->createPeriod($end, "{$date}T{$periods[$i + 1]['start']}", 'notWorkHours', 'not-work-hours', $resourceId);
                }

                if ($i === count($periods) - 1 && $period['end'] !== '24:00:00') {
                    $formattedPeriods[] = $this->createPeriod($end, "{$date}T24:00:00", 'notWorkHours', 'not-work-hours', $resourceId);
                }
            }
        }

        return $formattedPeriods;
    }

    private function createPeriod(string $start, string $end, string $groupId, string $className, ?int $resourceId = null): array
    {
        $period = [
            'groupId'   => $groupId,
            'start'     => $start,
            'end'       => $end,
            'display'   => 'background',
            'className' => $className,
        ];

        if ($resourceId !== null) {
            $period['resourceId'] = $resourceId;
        }

        return $period;
    }

    private function getTimeLimitsByProvider(array $queryParams, array $periods, Provider $provider): void
    {
        [$this->timeLimits['slotMinTime'], $this->timeLimits['slotMaxTime']] = $this->getTimeLimitsFromPeriods(
            $periods,
            $this->timeLimits['slotMinTime'],
            $this->timeLimits['slotMaxTime']
        );

        if ($this->timeLimits['slotMinTime'] === '24:00:00' && $this->timeLimits['slotMaxTime'] === '00:00:00') {
            [$this->timeLimits['slotMinTime'], $this->timeLimits['slotMaxTime']] = $this->getLimitsFromCompanyWorkHours();
        }

        if ($this->timeLimits['slotMinTime'] === '24:00:00' && $this->timeLimits['slotMaxTime'] === '00:00:00') {
            $this->timeLimits['slotMinTime'] = '09:00:00';
            $this->timeLimits['slotMaxTime'] = '17:00:00';
        }
    }

    private function getTimeLimitsFromPeriods(array $providerWorkDays, string $slotMinTime, string $slotMaxTime): array
    {
        foreach ($providerWorkDays as $providerWorkDay) {
            foreach ($providerWorkDay['periods'] as $period) {
                if ($period['groupId'] === 'dayOff') {
                    continue;
                }

                $slotMinTime = min($slotMinTime, $period['start']);
                $slotMaxTime = max($slotMaxTime, $period['end']);
            }
        }

        return [$slotMinTime, $slotMaxTime];
    }

    private function getLimitsFromCompanyWorkHours(): array
    {
        $settingsDS = $this->container->get('domain.settings.service');
        $slotMinTime = '24:00:00';
        $slotMaxTime = '00:00:00';
        $companyWorkHours = $settingsDS->getCategorySettings('weekSchedule');

        foreach ($companyWorkHours as $companyWorkHour) {
            if (!is_null($companyWorkHour['time'][0]) && !is_null($companyWorkHour['time'][1])) {
                $slotMinTime = min($slotMinTime, $companyWorkHour['time'][0] . ':00');
                $slotMaxTime = max($slotMaxTime, $companyWorkHour['time'][1] . ':00');
            }
        }

        return [$slotMinTime, $slotMaxTime];
    }

    private function getTimeLimitsFromAppointmentsAndEvents(array $queryParams): void
    {
        if (isset($queryParams['entitiesToShow']) && in_array('appointments', $queryParams['entitiesToShow'])) {
            [$this->timeLimits['slotMinTime'], $this->timeLimits['slotMaxTime']] =
                $this->getLimitsForAppointments($queryParams, $this->timeLimits['slotMinTime'], $this->timeLimits['slotMaxTime']);
        }

        if (isset($queryParams['entitiesToShow']) && in_array('events', $queryParams['entitiesToShow'])) {
            [$this->timeLimits['slotMinTime'], $this->timeLimits['slotMaxTime']] =
                $this->getLimitsForEvents($queryParams, $this->timeLimits['slotMinTime'], $this->timeLimits['slotMaxTime']);
        }

        [$this->timeLimits['slotMinTime'], $this->timeLimits['slotMaxTime']] =
            $this->getLimitsForBlockTime($queryParams, $this->timeLimits['slotMinTime'], $this->timeLimits['slotMaxTime']);
    }

    private function getLimitsForAppointments($queryParams, $slotMinTime, $slotMaxTime): array
    {
        $appointmentRepository = $this->container->get('domain.booking.appointment.repository');

        $statuses = isset($queryParams['statuses']) && in_array('pendingAppointments', $queryParams['statuses'])
            ? [BookingStatus::APPROVED, BookingStatus::PENDING]
            : [BookingStatus::APPROVED];

        $appointments = $appointmentRepository->getFiltered([
            'dates'     => $this->limitDates,
            'providers' => !empty($queryParams['providers']) ? $queryParams['providers'] : [],
            'statuses'  => $statuses
        ]);

        foreach ($appointments->getItems() as $appointment) {
            $startDateTime = $appointment->getBookingStart()->getValue()->setTimezone(new DateTimeZone($this->userTimezone))->sub(new DateInterval(
                'PT' . abs($appointment->getService()->getTimeBefore() ? $appointment->getService()->getTimeBefore()->getValue() : 0) . 'S'
            ));
            $endDateTime = $appointment->getBookingEnd()->getValue()->setTimezone(new DateTimeZone($this->userTimezone))->add(new DateInterval(
                'PT' . abs($appointment->getService()->getTimeAfter() ? $appointment->getService()->getTimeAfter()->getValue() : 0) . 'S'
            ));

            $startDate = $startDateTime->format('Y-m-d');
            $endDate = $endDateTime->format('Y-m-d');

            if ($startDate !== $endDate) {
                return ['00:00:00', '24:00:00'];
            }

            $slotMinTime = min($slotMinTime, $startDateTime->format('H:i:s'));
            $slotMaxTime = max($slotMaxTime, $endDateTime->format('H:i:s'));
        }

        return [$slotMinTime, $slotMaxTime];
    }

    private function getLimitsForEvents($queryParams, $slotMinTime, $slotMaxTime): array
    {
        $eventAS = $this->container->get('application.booking.event.service');

        $statuses = isset($queryParams['statuses']) && in_array('pendingAppointments', $queryParams['statuses'])
            ? [BookingStatus::APPROVED, BookingStatus::PENDING]
            : [BookingStatus::APPROVED];

        $events = $eventAS->getEventsByCriteria(
            [
                'dates'     => $this->limitDates,
                'providers' => !empty($queryParams['providers']) ? $queryParams['providers'] : null,
                'statuses'  => $statuses
            ],
            ['fetchEventsPeriods' => true],
            -1
        );

        foreach ($events->getItems() as $event) {
            foreach ($event->getPeriods()->getItems() as $period) {
                $startTime = (clone $period->getPeriodStart()->getValue())
                    ->setTimezone(new DateTimeZone($this->userTimezone))
                    ->format('H:i:s');
                $endTime   = (clone $period->getPeriodEnd()->getValue())
                    ->setTimezone(new DateTimeZone($this->userTimezone))
                    ->format('H:i:s');

                $endTime = $endTime === '00:00:00' ? '24:00:00' : $endTime;

                if ($endTime <= $startTime) {
                    return ['00:00:00', '24:00:00'];
                }

                $slotMinTime = min($slotMinTime, $startTime);
                $slotMaxTime = max($slotMaxTime, $endTime);
            }
        }

        return [$slotMinTime, $slotMaxTime];
    }

    private function getLimitsForBlockTime($queryParams, $slotMinTime, $slotMaxTime): array
    {
        $dayOffRepository = $this->container->get('domain.schedule.dayOff.repository');

        $queryParams['type'] = 'blockTime';
        $queryParams['dates'] = $this->limitDates;

        $blockTimes = $dayOffRepository->getFiltered($queryParams);

        foreach ($blockTimes->getItems() as $blockTime) {
            $startDateTime = $blockTime->getStartDate()->getValue()->setTimezone(new DateTimeZone($this->userTimezone));
            $endDateTime   = $blockTime->getEndDate()->getValue()->setTimezone(new DateTimeZone($this->userTimezone));

            $startDate = $startDateTime->format('Y-m-d');
            $endDate = $endDateTime->format('Y-m-d');

            if ($startDate !== $endDate) {
                return ['00:00:00', '24:00:00'];
            }

            $slotMinTime = min($slotMinTime, $startDateTime->format('H:i:s'));
            $slotMaxTime = max($slotMaxTime, $endDateTime->format('H:i:s'));
        }

        return [$slotMinTime, $slotMaxTime];
    }

    /**
     * @param array $allWorkDays
     * @param array $queryParams
     * @return void
     * @throws ContainerExceptionInterface
     * @throws DateInvalidTimeZoneException
     * @throws DateMalformedPeriodStringException
     * @throws InvalidArgumentException
     */
    private function processCompanyDaysOff(array &$allWorkDays, array $queryParams): void
    {
        $isDateRangeOverlapping = fn(DateTime $start1, DateTime $end1, DateTime $start2, DateTime $end2): bool =>
        $start1 <= $end2 && $end1 > $start2;

        $settingsDS = $this->container->get('domain.settings.service');
        $calendarStartDate = new DateTime($queryParams['calendarStartDate'] . ' 00:00:00', new DateTimeZone($this->userTimezone));
        $calendarEndDate = new DateTime($queryParams['calendarEndDate'] . ' 00:00:00', new DateTimeZone($this->userTimezone));

        $systemTimezone = DateTimeService::getTimeZone();
        $userTimezone = $this->userTimezone;

        $companyDaysOff = $settingsDS->getCategorySettings('daysOff');

        foreach ($companyDaysOff as $key => $companyDayOff) {
            $dayOffStartDate = (new DateTime($companyDayOff['startDate'] . ' 00:00:00', $systemTimezone))->setTimezone(new DateTimeZone($userTimezone));
            $dayOffEndDate = (new DateTime($companyDayOff['endDate'] . ' 23:59:59', $systemTimezone))->setTimezone(new DateTimeZone($userTimezone));

            if (!$isDateRangeOverlapping($calendarStartDate, $calendarEndDate, $dayOffStartDate, $dayOffEndDate)) {
                unset($companyDaysOff[$key]);
            }
        }

        foreach ($companyDaysOff as $companyDayOff) {
            $datePeriod = new DatePeriod(
                new DateTime($companyDayOff['startDate'] . ' 00:00:00', $systemTimezone),
                new DateInterval('P1D'),
                new DateTime($companyDayOff['endDate'] . ' 23:59:59', $systemTimezone)
            );
            foreach ($datePeriod as $date) {
                $this->mapPeriods(
                    $allWorkDays,
                    [
                        new Period(
                            new DateTimeValue(\DateTime::createFromFormat('H:i:s', '00:00:00')),
                            new DateTimeValue(\DateTime::createFromFormat('H:i:s', '00:00:00')),
                            new Collection(),
                            new Collection()
                        )
                    ],
                    $date->format('Y-m-d'),
                    $systemTimezone->getName(),
                    $userTimezone,
                    'dayOff'
                );
            }
        }
    }

    /**
     * @param array<string, mixed> $workDays
     * @param array<string, mixed> $queryParams
     *
     * @return array<string, mixed>
     */
    private function getRequestedWorkDays(array $workDays, array $queryParams): array
    {
        return array_filter(
            $workDays,
            function ($date) use ($queryParams) {
                return $date >= $queryParams['calendarStartDate'] && $date < $queryParams['calendarEndDate'];
            },
            ARRAY_FILTER_USE_KEY
        );
    }

    private function convertWorkPeriods($period, string $providerTimezone, string $userTimezone): DateTime
    {
        return (new DateTime($period->format('Y-m-d H:i:s'), new DateTimeZone($providerTimezone)))
            ->setTimezone(new DateTimeZone($userTimezone));
    }
}
