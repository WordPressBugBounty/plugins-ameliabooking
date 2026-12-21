<?php

/**
 * @copyright © Melograno Ventures. All rights reserved.
 * @licence   See LICENCE.md for license details.
 */

declare(strict_types=1);

namespace AmeliaBooking\Infrastructure\WP\MCP\Abilities\Employee;

use AmeliaBooking\Application\Controller\User\Provider\AddProviderController;
use AmeliaBooking\Domain\Collection\AbstractCollection;
use AmeliaBooking\Infrastructure\WP\MCP\Abilities\AbstractAmeliaAbility;
use AmeliaBooking\Infrastructure\WP\MCP\Support\McpApplicationInvoker;
use AmeliaBooking\Infrastructure\WP\MCP\Support\McpPermissions;
use DateTimeZone;
use WP_Error;

class AddEmployeeAbility extends AbstractAmeliaAbility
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
        return 'amelia/add-employee';
    }

    protected function getLabel(): string
    {
        return __('Add Employee', 'ameliabooking');
    }

    protected function getDescription(): string
    {
        if (!McpPermissions::isLocationsAvailable()) {
            return __(
                'Use when the user wants to add, create, or onboard a new employee/provider/staff member.' .
                ' ALWAYS confirm firstName, lastName, and email with the user before calling, and proactively suggest:' .
                ' 1) Working hours — omit workSchedule to automatically inherit the company working hours from Amelia Settings,' .
                ' or pass custom shifts/breaks in workSchedule;' .
                ' 2) Services — ask whether to assign specific serviceIds (from amelia/list-services) or set assignAllServices=true.',
                'ameliabooking'
            );
        }

        return __(
            'Use when the user wants to add, create, or onboard a new employee/provider/staff member.' .
            ' ALWAYS confirm firstName, lastName, and email with the user before calling, and proactively suggest:' .
            ' 1) Working hours — omit workSchedule to automatically inherit the company working hours from Amelia Settings,' .
            ' or pass custom shifts/breaks in workSchedule;' .
            ' 2) Location — if multiple locations exist (check amelia/list-locations), ask which locationId to assign' .
            ' (if only one location exists, it is assigned automatically);' .
            ' 3) Services — ask whether to assign specific serviceIds (from amelia/list-services) or set assignAllServices=true.',
            'ameliabooking'
        );
    }

    protected function getCategory(): string
    {
        return self::CATEGORY_WRITE;
    }

    /**
     * @return array<string, mixed>
     */
    protected function getInputSchema(): array
    {
        $properties = array(
            'firstName'         => array(
                'type'        => 'string',
                'description' => 'Employee first name (required). Confirm with the user before submitting.',
            ),
            'lastName'          => array(
                'type'        => 'string',
                'description' => 'Employee last name (required). Confirm with the user before submitting.',
            ),
            'email'             => array(
                'type'        => 'string',
                'format'      => 'email',
                'description' => 'Unique employee email address (required). Confirm with the user before submitting.',
            ),
            'phone'             => array(
                'type'        => 'string',
                'description' => 'Employee phone number (optional).',
            ),
        );

        if (McpPermissions::isLocationsAvailable()) {
            $properties['locationId'] = array(
                'type'        => 'integer',
                'description' => 'Primary location ID (optional when 0 or 1 location exists; required when multiple locations exist).' .
                    ' Use amelia/list-locations to inspect available locations or amelia/add-location to create one.',
            );
        }

        $properties['serviceIds']        = array(
            'type'        => 'array',
            'items'       => array('type' => 'integer'),
            'description' => 'IDs of existing services this employee performs (optional). Use amelia/list-services to find IDs.',
        );
        $properties['assignAllServices'] = array(
            'type'        => 'boolean',
            'description' => 'Set true to automatically assign all existing visible services to this employee. Default: false.',
        );
        $properties['workSchedule']      = array(
            'type'        => 'array',
            'description' => 'Optional custom weekly working hours. When omitted, company working hours from Amelia Settings' .
                ' (or Mon–Fri 09:00–17:00 fallback) are applied automatically so the employee is immediately bookable.',
            'items'       => array(
                'type'                 => 'object',
                'properties'           => array(
                    'day'       => array(
                        'type'        => 'string',
                        'enum'        => array(
                            'Monday',
                            'Tuesday',
                            'Wednesday',
                            'Thursday',
                            'Friday',
                            'Saturday',
                            'Sunday',
                        ),
                        'description' => 'Day of the week (Monday through Sunday). Alternatively pass dayIndex (1–7).',
                    ),
                    'dayIndex'  => array(
                        'type'        => 'integer',
                        'minimum'     => 1,
                        'maximum'     => 7,
                        'description' => 'ISO day index: 1 = Monday ... 7 = Sunday.',
                    ),
                    'startTime' => array(
                        'type'        => 'string',
                        'description' => 'Single-shift start time in HH:mm format (e.g. "09:00"). Ignored when periods[] is provided.',
                    ),
                    'endTime'   => array(
                        'type'        => 'string',
                        'description' => 'Single-shift end time in HH:mm format (e.g. "17:00"). Ignored when periods[] is provided.',
                    ),
                    'periods'   => array(
                        'type'        => 'array',
                        'description' => 'Multiple working shifts for this day (e.g. morning and afternoon shift).',
                        'items'       => array(
                            'type'                 => 'object',
                            'properties'           => array(
                                'startTime' => array('type' => 'string', 'description' => 'HH:mm'),
                                'endTime'   => array('type' => 'string', 'description' => 'HH:mm'),
                            ),
                            'required'             => array('startTime', 'endTime'),
                            'additionalProperties' => false,
                        ),
                    ),
                    'breaks'    => array(
                        'type'        => 'array',
                        'description' => 'Optional break intervals during the working day.',
                        'items'       => array(
                            'type'                 => 'object',
                            'properties'           => array(
                                'startTime' => array('type' => 'string', 'description' => 'HH:mm'),
                                'endTime'   => array('type' => 'string', 'description' => 'HH:mm'),
                            ),
                            'required'             => array('startTime', 'endTime'),
                            'additionalProperties' => false,
                        ),
                    ),
                ),
                'additionalProperties' => false,
            ),
        );

        if (McpPermissions::isTimezonesAvailable()) {
            $properties['timeZone'] = array(
                'type'        => 'string',
                'description' => 'Optional IANA timezone identifier (e.g. "Europe/Belgrade"). Defaults to the WordPress site timezone.',
            );
        }

        $properties['description'] = array(
            'type'        => 'string',
            'description' => 'Optional public bio/description shown on booking forms.',
        );
        $properties['note']        = array(
            'type'        => 'string',
            'description' => 'Optional internal admin note about the employee.',
        );
        $properties['status']      = array(
            'type'        => 'string',
            'enum'        => array('visible', 'hidden'),
            'description' => 'Employee status ("visible" or "hidden"). Default: "visible".',
        );
        $properties['show']        = array(
            'type'        => 'boolean',
            'description' => 'Whether to display the employee on frontend booking forms. Default: true.',
        );

        return array(
            'type'                 => 'object',
            'properties'           => $properties,
            'required'             => array('firstName', 'lastName', 'email'),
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
                'user'            => array(
                    'type'        => 'object',
                    'description' => 'The newly created employee',
                    'properties'  => array(
                        'id'                 => array('type' => 'integer', 'description' => 'Assigned employee/provider ID'),
                        'firstName'          => array('type' => 'string'),
                        'lastName'           => array('type' => 'string'),
                        'email'              => array('type' => 'string'),
                        'phone'              => array('type' => array('string', 'null')),
                        'type'               => array('type' => 'string', 'description' => 'Always "provider"'),
                        'status'             => array('type' => 'string'),
                        'show'               => array('type' => 'boolean'),
                        'locationId'         => array('type' => array('integer', 'null')),
                        'timeZone'           => array('type' => array('string', 'null')),
                        'assignedServiceIds' => array(
                            'type'  => 'array',
                            'items' => array('type' => 'integer'),
                        ),
                        'workingDays'        => array(
                            'type'  => 'array',
                            'items' => array(
                                'type'       => 'object',
                                'properties' => array(
                                    'dayIndex'     => array('type' => 'integer'),
                                    'day'          => array('type' => 'string'),
                                    'startTime'    => array('type' => 'string', 'description' => 'HH:mm'),
                                    'endTime'      => array('type' => 'string', 'description' => 'HH:mm'),
                                    'periodsCount' => array('type' => 'integer'),
                                    'breaksCount'  => array('type' => 'integer'),
                                ),
                            ),
                        ),
                    ),
                ),
                'appliedDefaults' => array(
                    'type'        => 'object',
                    'description' => 'Summary of defaults automatically applied by Amelia MCP',
                    'properties'  => array(
                        'scheduleSource'       => array(
                            'type'        => 'string',
                            'description' => '"custom_input", "company_settings", or "fallback_mon_fri_09_17"',
                        ),
                        'locationAutoAssigned' => array('type' => 'boolean'),
                        'servicesAssigned'     => array('type' => 'integer'),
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
        if (!McpPermissions::isMultipleEmployeesAvailable() && McpPermissions::getActiveProviderCount() > 0) {
            return new WP_Error(
                'amelia_feature_unavailable',
                __('Multiple employees are not available in Amelia Lite.', 'ameliabooking'),
                array('status' => 403)
            );
        }

        $email = sanitize_email((string) $input['email']);
        if ($email === '' || !is_email($email)) {
            return new WP_Error(
                'amelia_invalid_email',
                __('A valid employee email address is required.', 'ameliabooking'),
                array('status' => 400)
            );
        }

        $timeZone = null;
        if (!empty($input['timeZone'])) {
            if (!McpPermissions::isTimezonesAvailable()) {
                return new WP_Error(
                    'amelia_feature_unavailable',
                    __('Employee timezones are not available or enabled in your current Amelia setup.', 'ameliabooking'),
                    array('status' => 403)
                );
            }

            $candidateTz = sanitize_text_field((string) $input['timeZone']);
            if (!in_array($candidateTz, DateTimeZone::listIdentifiers(), true)) {
                return new WP_Error(
                    'amelia_invalid_timezone',
                    sprintf(
                        /* translators: %s: invalid timezone identifier */
                        __('Invalid IANA timeZone "%s". Example valid value: "Europe/Belgrade".', 'ameliabooking'),
                        $candidateTz
                    ),
                    array('status' => 400)
                );
            }
            $timeZone = $candidateTz;
        }

        $locationResolution = self::resolveLocationId(
            isset($input['locationId']) ? (int) $input['locationId'] : null
        );
        if ($locationResolution instanceof WP_Error) {
            return $locationResolution;
        }

        $locationId           = $locationResolution['locationId'];
        $locationAutoAssigned = $locationResolution['autoAssigned'];

        $serviceList = self::resolveAssignedServices(
            !empty($input['serviceIds']) && is_array($input['serviceIds']) ? $input['serviceIds'] : array(),
            !empty($input['assignAllServices'])
        );
        if ($serviceList instanceof WP_Error) {
            return $serviceList;
        }

        $scheduleResolution = self::resolveWorkSchedule(
            array_key_exists('workSchedule', $input) && is_array($input['workSchedule']) ? $input['workSchedule'] : null,
            $locationId
        );
        if ($scheduleResolution instanceof WP_Error) {
            return $scheduleResolution;
        }

        $weekDayList    = $scheduleResolution['weekDayList'];
        $scheduleSource = $scheduleResolution['source'];

        $status = !empty($input['status']) && in_array($input['status'], array('visible', 'hidden'), true)
            ? (string) $input['status']
            : 'visible';
        $show   = isset($input['show']) ? (bool) $input['show'] : true;

        $body = array(
            'type'                         => 'provider',
            'status'                       => $status,
            'show'                         => $show,
            'externalId'                   => 0,
            'firstName'                    => sanitize_text_field((string) $input['firstName']),
            'lastName'                     => sanitize_text_field((string) $input['lastName']),
            'email'                        => $email,
            'phone'                        => !empty($input['phone']) ? sanitize_text_field((string) $input['phone']) : '',
            'locationId'                   => $locationId,
            'timeZone'                     => $timeZone,
            'description'                  => !empty($input['description'])
                ? sanitize_textarea_field((string) $input['description'])
                : '',
            'note'                         => !empty($input['note'])
                ? sanitize_textarea_field((string) $input['note'])
                : '',
            'sendEmployeePanelAccessEmail' => false,
            'serviceList'                  => $serviceList,
            'weekDayList'                  => $weekDayList,
            'specialDayList'               => array(),
            'dayOffList'                   => array(),
        );

        $data = McpApplicationInvoker::invoke(AddProviderController::class, $body);
        if ($data instanceof WP_Error) {
            return $data;
        }

        $data        = is_array($data) ? $data : array();
        $createdUser = isset($data['user']) && is_array($data['user']) ? $data['user'] : array();
        $assignedIds = array();

        if (!empty($createdUser['serviceList']) && is_array($createdUser['serviceList'])) {
            foreach ($createdUser['serviceList'] as $service) {
                if (is_array($service) && isset($service['id'])) {
                    $assignedIds[] = (int) $service['id'];
                }
            }
        }

        $persistedWeekDays = isset($createdUser['weekDayList']) && is_array($createdUser['weekDayList'])
            ? $createdUser['weekDayList']
            : $weekDayList;

        return array(
            'user'            => array(
                'id'                 => isset($createdUser['id']) ? (int) $createdUser['id'] : 0,
                'firstName'          => isset($createdUser['firstName']) ? (string) $createdUser['firstName'] : $body['firstName'],
                'lastName'           => isset($createdUser['lastName']) ? (string) $createdUser['lastName'] : $body['lastName'],
                'email'              => isset($createdUser['email']) ? (string) $createdUser['email'] : $email,
                'phone'              => !empty($createdUser['phone']) ? (string) $createdUser['phone'] : null,
                'type'               => 'provider',
                'status'             => isset($createdUser['status']) ? (string) $createdUser['status'] : $status,
                'show'               => array_key_exists('show', $createdUser) ? (bool) $createdUser['show'] : $show,
                'locationId'         => !empty($createdUser['locationId']) ? (int) $createdUser['locationId'] : $locationId,
                'timeZone'           => !empty($createdUser['timeZone']) ? (string) $createdUser['timeZone'] : $timeZone,
                'assignedServiceIds' => $assignedIds,
                'workingDays'        => self::summarizeWeekDayList($persistedWeekDays),
            ),
            'appliedDefaults' => array(
                'scheduleSource'       => $scheduleSource,
                'locationAutoAssigned' => $locationAutoAssigned,
                'servicesAssigned'     => count($assignedIds),
            ),
        );
    }

    public function checkPermission(): bool
    {
        return McpPermissions::canAddEmployee();
    }

    /**
     * Build backend `weekDayList` from custom MCP `workSchedule` entries.
     *
     * @param array<int, mixed> $workSchedule
     * @param int|null          $locationId
     * @return array<int, array<string, mixed>>|WP_Error
     */
    public static function buildWeekDayListFromInput(array $workSchedule, ?int $locationId = null)
    {
        $byDayIndex = array();

        foreach ($workSchedule as $entry) {
            if (!is_array($entry)) {
                continue;
            }

            $dayIndex = self::resolveDayIndex($entry);
            if ($dayIndex === null) {
                return new WP_Error(
                    'amelia_invalid_schedule',
                    __('Each workSchedule item must specify a valid day ("Monday"–"Sunday") or dayIndex (1–7).', 'ameliabooking'),
                    array('status' => 400)
                );
            }

            $rawPeriods = array();
            if (!empty($entry['periods']) && is_array($entry['periods'])) {
                $rawPeriods = $entry['periods'];
            } elseif (!empty($entry['startTime']) && !empty($entry['endTime'])) {
                $rawPeriods = array(
                    array(
                        'startTime' => $entry['startTime'],
                        'endTime'   => $entry['endTime'],
                    ),
                );
            }

            if ($rawPeriods === array()) {
                continue;
            }

            if (isset($byDayIndex[$dayIndex])) {
                // A second entry for the same day would silently replace the first one's shifts.
                return new WP_Error(
                    'amelia_invalid_schedule',
                    sprintf(
                        /* translators: %s: weekday name */
                        __('workSchedule lists %s more than once. Put all of that day\'s shifts in one entry\'s periods[].', 'ameliabooking'),
                        self::DAY_NAMES[$dayIndex]
                    ),
                    array('status' => 400)
                );
            }

            $periodList = array();
            foreach ($rawPeriods as $period) {
                if (!is_array($period)) {
                    continue;
                }
                $start = self::normalizeTime(isset($period['startTime']) ? $period['startTime'] : null);
                $end   = self::normalizeTime(isset($period['endTime']) ? $period['endTime'] : null);

                if ($start === null || $end === null || $start >= $end) {
                    return new WP_Error(
                        'amelia_invalid_schedule',
                        sprintf(
                            /* translators: %s: weekday name */
                            __('Invalid shift startTime/endTime on %s. Use HH:mm with startTime earlier than endTime.', 'ameliabooking'),
                            self::DAY_NAMES[$dayIndex]
                        ),
                        array('status' => 400)
                    );
                }

                $periodList[] = self::createBackendPeriod($start, $end, $locationId);
            }

            $timeOutList = array();
            if (!empty($entry['breaks']) && is_array($entry['breaks'])) {
                foreach ($entry['breaks'] as $breakItem) {
                    if (!is_array($breakItem)) {
                        continue;
                    }
                    $breakStart = self::normalizeTime(isset($breakItem['startTime']) ? $breakItem['startTime'] : null);
                    $breakEnd   = self::normalizeTime(isset($breakItem['endTime']) ? $breakItem['endTime'] : null);

                    if ($breakStart === null || $breakEnd === null || $breakStart >= $breakEnd) {
                        return new WP_Error(
                            'amelia_invalid_schedule',
                            sprintf(
                                /* translators: %s: weekday name */
                                __('Invalid break startTime/endTime on %s. Use HH:mm with startTime earlier than endTime.', 'ameliabooking'),
                                self::DAY_NAMES[$dayIndex]
                            ),
                            array('status' => 400)
                        );
                    }

                    $timeOutList[] = array(
                        'startTime' => $breakStart,
                        'endTime'   => $breakEnd,
                    );
                }
            }

            if ($periodList === array()) {
                continue;
            }

            usort($periodList, static function (array $a, array $b): int {
                return strcmp((string) $a['startTime'], (string) $b['startTime']);
            });

            $lastPeriod            = $periodList[count($periodList) - 1];
            $byDayIndex[$dayIndex] = array(
                'dayIndex'    => $dayIndex,
                'startTime'   => $periodList[0]['startTime'],
                'endTime'     => $lastPeriod['endTime'],
                'periodList'  => $periodList,
                'timeOutList' => $timeOutList,
            );
        }

        if ($byDayIndex === array()) {
            return new WP_Error(
                'amelia_invalid_schedule',
                __('workSchedule must contain at least one working day, or omit workSchedule to inherit company hours.', 'ameliabooking'),
                array('status' => 400)
            );
        }

        ksort($byDayIndex);

        return array_values($byDayIndex);
    }

    /**
     * Convert Amelia Settings `weekSchedule` into backend `weekDayList`.
     *
     * @param mixed    $companyWeekSchedule
     * @param int|null $locationId
     * @return array<int, array<string, mixed>>
     */
    public static function buildWeekDayListFromCompanySettings($companyWeekSchedule, ?int $locationId = null): array
    {
        if (!is_array($companyWeekSchedule)) {
            return array();
        }

        $weekDayList = array();

        foreach (array_values($companyWeekSchedule) as $index => $scheduleDay) {
            if (!is_array($scheduleDay)) {
                continue;
            }

            $dayIndex = $index + 1;
            if ($dayIndex > 7) {
                break;
            }

            $periodList = array();
            if (!empty($scheduleDay['periods']) && is_array($scheduleDay['periods'])) {
                foreach ($scheduleDay['periods'] as $period) {
                    if (!is_array($period) || empty($period['time']) || !is_array($period['time'])) {
                        continue;
                    }
                    $times = array_values($period['time']);
                    $start = self::normalizeTime(isset($times[0]) ? $times[0] : null);
                    $end   = self::normalizeTime(isset($times[1]) ? $times[1] : null);

                    if ($start !== null && $end !== null && $start < $end) {
                        $periodList[] = self::createBackendPeriod($start, $end, $locationId);
                    }
                }
            }

            if ($periodList === array() && !empty($scheduleDay['time']) && is_array($scheduleDay['time'])) {
                $times = array_values($scheduleDay['time']);
                $start = self::normalizeTime(isset($times[0]) ? $times[0] : null);
                $end   = self::normalizeTime(isset($times[1]) ? $times[1] : null);

                if ($start !== null && $end !== null && $start < $end) {
                    $periodList[] = self::createBackendPeriod($start, $end, $locationId);
                }
            }

            if ($periodList === array()) {
                continue;
            }

            $timeOutList = array();
            if (!empty($scheduleDay['breaks']) && is_array($scheduleDay['breaks'])) {
                foreach ($scheduleDay['breaks'] as $breakItem) {
                    if (!is_array($breakItem) || empty($breakItem['time']) || !is_array($breakItem['time'])) {
                        continue;
                    }
                    $times      = array_values($breakItem['time']);
                    $breakStart = self::normalizeTime(isset($times[0]) ? $times[0] : null);
                    $breakEnd   = self::normalizeTime(isset($times[1]) ? $times[1] : null);

                    if ($breakStart !== null && $breakEnd !== null && $breakStart < $breakEnd) {
                        $timeOutList[] = array(
                            'startTime' => $breakStart,
                            'endTime'   => $breakEnd,
                        );
                    }
                }
            }

            usort($periodList, static function (array $a, array $b): int {
                return strcmp((string) $a['startTime'], (string) $b['startTime']);
            });

            $lastPeriod    = $periodList[count($periodList) - 1];
            $weekDayList[] = array(
                'dayIndex'    => $dayIndex,
                'startTime'   => $periodList[0]['startTime'],
                'endTime'     => $lastPeriod['endTime'],
                'periodList'  => $periodList,
                'timeOutList' => $timeOutList,
            );
        }

        return $weekDayList;
    }

    /**
     * Standard Monday–Friday 09:00–17:00 fallback when company settings have no working hours configured.
     *
     * @param int|null $locationId
     * @return array<int, array<string, mixed>>
     */
    public static function buildFallbackWeekDayList(?int $locationId = null): array
    {
        $weekDayList = array();
        for ($dayIndex = 1; $dayIndex <= 5; $dayIndex++) {
            $weekDayList[] = array(
                'dayIndex'    => $dayIndex,
                'startTime'   => '09:00:00',
                'endTime'     => '17:00:00',
                'periodList'  => array(self::createBackendPeriod('09:00:00', '17:00:00', $locationId)),
                'timeOutList' => array(),
            );
        }

        return $weekDayList;
    }

    /**
     * @param array<int, mixed> $weekDayList
     * @return array<int, array<string, mixed>>
     */
    public static function summarizeWeekDayList(array $weekDayList): array
    {
        $summary = array();

        foreach ($weekDayList as $weekDay) {
            if (!is_array($weekDay) || !isset($weekDay['dayIndex'])) {
                continue;
            }

            $dayIndex = (int) $weekDay['dayIndex'];
            $start    = isset($weekDay['startTime']) ? substr((string) $weekDay['startTime'], 0, 5) : '';
            $end      = isset($weekDay['endTime']) ? substr((string) $weekDay['endTime'], 0, 5) : '';

            $summary[] = array(
                'dayIndex'     => $dayIndex,
                'day'          => isset(self::DAY_NAMES[$dayIndex]) ? self::DAY_NAMES[$dayIndex] : 'Day' . $dayIndex,
                'startTime'    => $start,
                'endTime'      => $end,
                'periodsCount' => isset($weekDay['periodList']) && is_array($weekDay['periodList'])
                    ? count($weekDay['periodList'])
                    : 0,
                'breaksCount'  => isset($weekDay['timeOutList']) && is_array($weekDay['timeOutList'])
                    ? count($weekDay['timeOutList'])
                    : 0,
            );
        }

        return $summary;
    }

    /**
     * @param int|null $requestedLocationId
     * @return array{locationId: int|null, autoAssigned: bool}|WP_Error
     */
    private static function resolveLocationId(?int $requestedLocationId)
    {
        if (!McpPermissions::isLocationsAvailable()) {
            if ($requestedLocationId !== null && $requestedLocationId > 0) {
                return new WP_Error(
                    'amelia_feature_unavailable',
                    __('Locations are not available in your current Amelia plan.', 'ameliabooking'),
                    array('status' => 403)
                );
            }

            return array(
                'locationId'   => null,
                'autoAssigned' => false,
            );
        }

        $locationsCollection = McpApplicationInvoker::getContainer()
            ->get('domain.locations.repository')
            ->getAllOrderedByName();

        $activeLocations = array();
        if ($locationsCollection instanceof AbstractCollection) {
            foreach ($locationsCollection->toArray() as $loc) {
                if (is_array($loc) && isset($loc['id']) && (!isset($loc['status']) || $loc['status'] !== 'disabled')) {
                    $activeLocations[(int) $loc['id']] = isset($loc['name']) ? (string) $loc['name'] : ('#' . $loc['id']);
                }
            }
        }

        if ($requestedLocationId !== null && $requestedLocationId > 0) {
            if (!array_key_exists($requestedLocationId, $activeLocations)) {
                return new WP_Error(
                    'amelia_not_found',
                    sprintf(
                        /* translators: 1: location ID, 2: available locations summary */
                        __('Location ID %1$d not found. Available locations: %2$s', 'ameliabooking'),
                        $requestedLocationId,
                        self::formatLocationOptions($activeLocations)
                    ),
                    array('status' => 404)
                );
            }

            return array(
                'locationId'   => $requestedLocationId,
                'autoAssigned' => false,
            );
        }

        if (count($activeLocations) === 0) {
            return array(
                'locationId'   => null,
                'autoAssigned' => false,
            );
        }

        if (count($activeLocations) === 1) {
            $ids = array_keys($activeLocations);

            return array(
                'locationId'   => (int) $ids[0],
                'autoAssigned' => true,
            );
        }

        return new WP_Error(
            'amelia_location_required',
            sprintf(
                /* translators: %s: available locations list */
                __('Multiple locations exist in Amelia. Ask the user to choose locationId from: %s', 'ameliabooking'),
                self::formatLocationOptions($activeLocations)
            ),
            array('status' => 400)
        );
    }

    /**
     * @param array<int, string> $locations
     */
    private static function formatLocationOptions(array $locations): string
    {
        if ($locations === array()) {
            return __('none configured', 'ameliabooking');
        }

        $parts = array();
        foreach ($locations as $id => $name) {
            $parts[] = sprintf('#%d %s', $id, $name);
        }

        return implode(', ', $parts);
    }

    /**
     * @param array<int, mixed> $serviceIds
     * @param bool              $assignAllServices
     * @return array<int, array<string, mixed>>|WP_Error
     */
    private static function resolveAssignedServices(array $serviceIds, bool $assignAllServices)
    {
        $serviceRepo = McpApplicationInvoker::getContainer()->get('domain.bookable.service.repository');

        if ($assignAllServices) {
            $allServices = $serviceRepo->getAllArrayIndexedById();
            if (!$allServices instanceof AbstractCollection) {
                return array();
            }

            $list = array();
            foreach ($allServices->toArray() as $service) {
                if (is_array($service) && (!isset($service['status']) || $service['status'] === 'visible')) {
                    $list[] = $service;
                }
            }

            return $list;
        }

        $normalizedIds = array_values(array_unique(array_filter(array_map('intval', $serviceIds), static function (int $id): bool {
            return $id > 0;
        })));

        if ($normalizedIds === array()) {
            return array();
        }

        $found = $serviceRepo->getAllArrayIndexedById($normalizedIds);
        if (!$found instanceof AbstractCollection) {
            return new WP_Error(
                'amelia_not_found',
                __('Requested services could not be loaded. Use amelia/list-services to verify IDs.', 'ameliabooking'),
                array('status' => 404)
            );
        }

        $foundArray = $found->toArray();
        foreach ($normalizedIds as $id) {
            if (!isset($foundArray[$id])) {
                return new WP_Error(
                    'amelia_not_found',
                    sprintf(
                        /* translators: %d: missing service ID */
                        __('Service ID %d not found. Use amelia/list-services to find valid IDs.', 'ameliabooking'),
                        $id
                    ),
                    array('status' => 404)
                );
            }
        }

        return array_values($foundArray);
    }

    /**
     * @param array<int, mixed>|null $customSchedule
     * @param int|null               $locationId
     * @return array{weekDayList: array<int, array<string, mixed>>, source: string}|WP_Error
     */
    private static function resolveWorkSchedule(?array $customSchedule, ?int $locationId)
    {
        if ($customSchedule !== null) {
            $built = self::buildWeekDayListFromInput($customSchedule, $locationId);
            if ($built instanceof WP_Error) {
                return $built;
            }

            return array(
                'weekDayList' => $built,
                'source'      => 'custom_input',
            );
        }

        $companySchedule = McpApplicationInvoker::getContainer()
            ->getSettingsService()
            ->getCategorySettings('weekSchedule');

        $fromSettings = self::buildWeekDayListFromCompanySettings($companySchedule, $locationId);
        if ($fromSettings !== array()) {
            return array(
                'weekDayList' => $fromSettings,
                'source'      => 'company_settings',
            );
        }

        return array(
            'weekDayList' => self::buildFallbackWeekDayList($locationId),
            'source'      => 'fallback_mon_fri_09_17',
        );
    }

    /**
     * @param array<string, mixed> $entry
     */
    private static function resolveDayIndex(array $entry): ?int
    {
        if (isset($entry['dayIndex'])) {
            $idx = (int) $entry['dayIndex'];

            return ($idx >= 1 && $idx <= 7) ? $idx : null;
        }

        if (!empty($entry['day']) && is_string($entry['day'])) {
            $needle = strtolower(trim($entry['day']));
            foreach (self::DAY_NAMES as $idx => $name) {
                if (strtolower($name) === $needle || substr(strtolower($name), 0, 3) === $needle) {
                    return $idx;
                }
            }
        }

        return null;
    }

    /**
     * Normalize "HH:mm" or "HH:mm:ss" into "HH:mm:ss", or return null if invalid.
     *
     * @param mixed $value
     */
    public static function normalizeTime($value): ?string
    {
        if (!is_string($value)) {
            return null;
        }

        $trimmed = trim($value);
        if ($trimmed === '24:00' || $trimmed === '24:00:00') {
            return '24:00:00';
        }

        if (!preg_match('/^(\d{2}):(\d{2})(?::(\d{2}))?$/', $trimmed, $matches)) {
            return null;
        }

        $hour   = (int) $matches[1];
        $minute = (int) $matches[2];
        $second = isset($matches[3]) ? (int) $matches[3] : 0;

        if ($hour > 23 || $minute > 59 || $second > 59) {
            return null;
        }

        return sprintf('%02d:%02d:%02d', $hour, $minute, $second);
    }

    /**
     * @param string   $startTime  HH:mm:ss
     * @param string   $endTime    HH:mm:ss
     * @param int|null $locationId
     * @return array<string, mixed>
     */
    private static function createBackendPeriod(string $startTime, string $endTime, ?int $locationId): array
    {
        return array(
            'id'                 => null,
            'locationId'         => $locationId,
            'startTime'          => $startTime,
            'endTime'            => $endTime,
            'periodServiceList'  => array(),
            'periodLocationList' => $locationId !== null
                ? array(array('id' => null, 'locationId' => $locationId))
                : array(),
        );
    }
}
