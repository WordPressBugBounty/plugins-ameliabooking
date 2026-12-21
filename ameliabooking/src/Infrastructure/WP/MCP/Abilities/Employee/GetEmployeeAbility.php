<?php

/**
 * @copyright © Melograno Ventures. All rights reserved.
 * @licence   See LICENCE.md for license details.
 */

declare(strict_types=1);

namespace AmeliaBooking\Infrastructure\WP\MCP\Abilities\Employee;

use AmeliaBooking\Domain\Entity\User\Provider;
use AmeliaBooking\Infrastructure\Common\Exceptions\NotFoundException;
use AmeliaBooking\Infrastructure\WP\MCP\Abilities\AbstractAmeliaAbility;
use AmeliaBooking\Infrastructure\WP\MCP\Abilities\Schedule\ManageDayOffAbility;
use AmeliaBooking\Infrastructure\WP\MCP\Abilities\Schedule\ManageSpecialDayAbility;
use AmeliaBooking\Infrastructure\WP\MCP\Support\McpApplicationInvoker;
use AmeliaBooking\Infrastructure\WP\MCP\Support\McpDataHelper;
use AmeliaBooking\Infrastructure\WP\MCP\Support\McpPermissions;
use Throwable;
use WP_Error;

class GetEmployeeAbility extends AbstractAmeliaAbility
{
    /** @var array<int, string> */
    private const DAY_NAMES = array(
        1 => 'Monday',
        2 => 'Tuesday',
        3 => 'Wednesday',
        4 => 'Thursday',
        5 => 'Friday',
        6 => 'Saturday',
        7 => 'Sunday',
    );

    public function getName(): string
    {
        return 'amelia/get-employee';
    }

    protected function getLabel(): string
    {
        return __('Get Employee Details', 'ameliabooking');
    }

    protected function getDescription(): string
    {
        return __(
            'Use when you need the complete profile, assigned services, weekly working shifts, breaks, days off'
            . ' (including dayOffId values), and special days (including specialDayId values) for a specific employee'
            . ' before calling amelia/update-employee, amelia/update-employee-schedule, amelia/manage-day-off, or'
            . ' amelia/manage-special-day.',
            'ameliabooking'
        );
    }

    protected function getCategory(): string
    {
        return self::CATEGORY_READ;
    }

    /**
     * @return array<string, mixed>
     */
    protected function getInputSchema(): array
    {
        $properties              = array();
        $isAuthenticatedProvider = get_current_user_id() > 0 && McpPermissions::isProvider();

        if (McpPermissions::isMultipleEmployeesAvailable() && !$isAuthenticatedProvider) {
            $properties['employeeId'] = array(
                'type'        => 'integer',
                'minimum'     => 1,
                'description' => 'Employee/provider ID to inspect (use amelia/list-employees to find IDs; '
                    . 'defaults to your own ID when logged in as an employee).',
            );
        }

        return array(
            'type'                 => 'object',
            'default'              => array(),
            'properties'           => $properties,
            'additionalProperties' => false,
        );
    }

    /**
     * @return array<string, mixed>
     */
    protected function getOutputSchema(): array
    {
        return array(
            'type'       => 'object',
            'properties' => array(
                'user' => array(
                    'type'       => 'object',
                    'properties' => array(
                        'id'               => array('type' => 'integer'),
                        'firstName'        => array('type' => 'string'),
                        'lastName'         => array('type' => 'string'),
                        'email'            => array('type' => array('string', 'null')),
                        'phone'            => array('type' => array('string', 'null')),
                        'type'             => array('type' => 'string'),
                        'status'           => array('type' => 'string'),
                        'show'             => array('type' => 'boolean'),
                        'locationId'       => array('type' => array('integer', 'null')),
                        'timeZone'         => array('type' => array('string', 'null')),
                        'description'      => array('type' => array('string', 'null')),
                        'note'             => array('type' => array('string', 'null')),
                        'serviceList'      => array(
                            'type'  => 'array',
                            'items' => array('type' => 'object'),
                        ),
                        'workSchedule'     => array(
                            'type'  => 'array',
                            'items' => array('type' => 'object'),
                        ),
                        'daysOff'          => array(
                            'type'  => 'array',
                            'items' => array('type' => 'object'),
                        ),
                        'specialDays'      => array(
                            'type'  => 'array',
                            'items' => array('type' => 'object'),
                        ),
                        'specialDaysCount' => array('type' => 'integer'),
                    ),
                ),
            ),
        );
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>|WP_Error
     */
    public function execute(array $input)
    {
        $resolvedId = UpdateEmployeeScheduleAbility::resolveTargetEmployeeId(
            isset($input['employeeId']) ? $input['employeeId'] : null
        );
        if ($resolvedId instanceof WP_Error) {
            return $resolvedId;
        }

        $container  = McpApplicationInvoker::getContainer();
        $providerAS = $container->get('application.user.provider.service');

        try {
            $provider = $providerAS->getProviderWithServicesAndSchedule($resolvedId);
            if (!$provider instanceof Provider) {
                throw new NotFoundException('Provider not found');
            }
        } catch (Throwable $e) {
            return new WP_Error(
                'amelia_not_found',
                sprintf(
                    /* translators: %d: employee ID */
                    __('Employee ID %d not found. Use amelia/list-employees to find valid IDs.', 'ameliabooking'),
                    $resolvedId
                ),
                array('status' => 404)
            );
        }

        $providerAS->modifyPeriodsWithSingleLocationAfterFetch($provider->getWeekDayList());
        $providerAS->modifyPeriodsWithSingleLocationAfterFetch($provider->getSpecialDayList());

        return array(
            'user' => self::projectEmployeeDetails($provider->toArray(), McpPermissions::isProvider()),
        );
    }

    public function checkPermission(): bool
    {
        return McpPermissions::canReadEmployees();
    }

    /**
     * @param array<string, mixed> $user
     * @return array<string, mixed>
     */
    public static function projectEmployeeDetails(array $user, bool $redactInternalNote = false): array
    {
        $services = McpDataHelper::mapList(
            isset($user['serviceList']) ? $user['serviceList'] : array(),
            static function ($service) {
                return array(
                    'id'          => isset($service['id']) ? McpDataHelper::toInt($service['id']) : 0,
                    'name'        => isset($service['name']) ? McpDataHelper::toString($service['name']) : '',
                    'price'       => isset($service['price']) ? McpDataHelper::toFloat($service['price']) : 0.0,
                    'duration'    => isset($service['duration']) ? McpDataHelper::toInt($service['duration']) : 0,
                    'minCapacity' => isset($service['minCapacity']) ? McpDataHelper::toInt($service['minCapacity'], 1) : 1,
                    'maxCapacity' => isset($service['maxCapacity']) ? McpDataHelper::toInt($service['maxCapacity'], 1) : 1,
                    'categoryId'  => isset($service['categoryId']) ? McpDataHelper::toInt($service['categoryId']) : 0,
                    'status'      => isset($service['status']) ? McpDataHelper::toString($service['status']) : '',
                );
            }
        );

        $workSchedule = self::projectWorkSchedule(isset($user['weekDayList']) ? $user['weekDayList'] : array());
        $daysOff      = ManageDayOffAbility::projectDaysOff(isset($user['dayOffList']) ? $user['dayOffList'] : array());
        $specialDays  = ManageSpecialDayAbility::projectSpecialDays(
            isset($user['specialDayList']) ? $user['specialDayList'] : array()
        );

        $note = !$redactInternalNote && !empty($user['note'])
            ? McpDataHelper::toString($user['note'])
            : null;

        return array(
            'id'               => isset($user['id']) ? McpDataHelper::toInt($user['id']) : 0,
            'firstName'        => isset($user['firstName']) ? McpDataHelper::toString($user['firstName']) : '',
            'lastName'         => isset($user['lastName']) ? McpDataHelper::toString($user['lastName']) : '',
            'email'            => !empty($user['email']) ? McpDataHelper::toString($user['email']) : null,
            'phone'            => !empty($user['phone']) ? McpDataHelper::toString($user['phone']) : null,
            'type'             => isset($user['type']) ? McpDataHelper::toString($user['type'], 'provider') : 'provider',
            'status'           => isset($user['status']) ? McpDataHelper::toString($user['status'], 'visible') : 'visible',
            'show'             => array_key_exists('show', $user) ? McpDataHelper::toBool($user['show'], true) : true,
            'locationId'       => !empty($user['locationId']) ? McpDataHelper::toInt($user['locationId']) : null,
            'timeZone'         => !empty($user['timeZone']) ? McpDataHelper::toString($user['timeZone']) : null,
            'description'      => !empty($user['description']) ? McpDataHelper::toString($user['description']) : null,
            'note'             => $note,
            'serviceList'      => $services,
            'workSchedule'     => $workSchedule,
            'daysOff'          => $daysOff,
            'specialDays'      => $specialDays,
            'specialDaysCount' => count($specialDays),
        );
    }

    /**
     * @param mixed $rawWeekDayList
     * @return array<int, array<string, mixed>>
     */
    public static function projectWorkSchedule($rawWeekDayList): array
    {
        if (!is_array($rawWeekDayList)) {
            return array();
        }

        $days = array();
        foreach ($rawWeekDayList as $weekDay) {
            if (!is_array($weekDay)) {
                continue;
            }
            $dayIndex = isset($weekDay['dayIndex']) ? McpDataHelper::toInt($weekDay['dayIndex']) : 0;
            if (!isset(self::DAY_NAMES[$dayIndex])) {
                continue;
            }

            $shifts = array();
            if (isset($weekDay['periodList']) && is_array($weekDay['periodList'])) {
                foreach ($weekDay['periodList'] as $period) {
                    if (!is_array($period)) {
                        continue;
                    }
                    $pStart = substr(McpDataHelper::toString(isset($period['startTime']) ? $period['startTime'] : ''), 0, 5);
                    $pEnd   = substr(McpDataHelper::toString(isset($period['endTime']) ? $period['endTime'] : ''), 0, 5);
                    if ($pStart !== '' && $pEnd !== '') {
                        $shifts[] = array(
                            'startTime' => $pStart,
                            'endTime'   => $pEnd,
                        );
                    }
                }
            }

            $breaks = array();
            if (isset($weekDay['timeOutList']) && is_array($weekDay['timeOutList'])) {
                foreach ($weekDay['timeOutList'] as $timeout) {
                    if (!is_array($timeout)) {
                        continue;
                    }
                    $bStart = substr(McpDataHelper::toString(isset($timeout['startTime']) ? $timeout['startTime'] : ''), 0, 5);
                    $bEnd   = substr(McpDataHelper::toString(isset($timeout['endTime']) ? $timeout['endTime'] : ''), 0, 5);
                    if ($bStart !== '' && $bEnd !== '') {
                        $breaks[] = array(
                            'startTime' => $bStart,
                            'endTime'   => $bEnd,
                        );
                    }
                }
            }

            $dayStart = substr(McpDataHelper::toString(isset($weekDay['startTime']) ? $weekDay['startTime'] : ''), 0, 5);
            $dayEnd   = substr(McpDataHelper::toString(isset($weekDay['endTime']) ? $weekDay['endTime'] : ''), 0, 5);

            $days[] = array(
                'dayIndex'  => $dayIndex,
                'day'       => self::DAY_NAMES[$dayIndex],
                'startTime' => $dayStart,
                'endTime'   => $dayEnd,
                'shifts'    => $shifts,
                'breaks'    => $breaks,
            );
        }

        usort($days, static function (array $a, array $b): int {
            return (int) $a['dayIndex'] - (int) $b['dayIndex'];
        });

        return $days;
    }
}
