<?php

/**
 * @copyright © Melograno Ventures. All rights reserved.
 * @licence   See LICENCE.md for license details.
 */

declare(strict_types=1);

namespace AmeliaBooking\Infrastructure\WP\MCP\Abilities\Schedule;

use AmeliaBooking\Application\Controller\User\Provider\UpdateProviderController;
use AmeliaBooking\Domain\Entity\User\Provider;
use AmeliaBooking\Infrastructure\Common\Exceptions\NotFoundException;
use AmeliaBooking\Infrastructure\WP\MCP\Abilities\AbstractAmeliaAbility;
use AmeliaBooking\Infrastructure\WP\MCP\Abilities\Employee\UpdateEmployeeScheduleAbility;
use AmeliaBooking\Infrastructure\WP\MCP\Support\McpApplicationInvoker;
use AmeliaBooking\Infrastructure\WP\MCP\Support\McpDataHelper;
use AmeliaBooking\Infrastructure\WP\MCP\Support\McpPermissions;
use Throwable;
use WP_Error;

class ManageSpecialDayAbility extends AbstractAmeliaAbility
{
    public function getName(): string
    {
        return 'amelia/manage-special-day';
    }

    protected function getLabel(): string
    {
        return __('Manage Employee Special Day', 'ameliabooking');
    }

    protected function getDescription(): string
    {
        return __(
            'Use when the user wants to add, update, or remove a special working day (custom working hours,' .
            ' services, or locations for a specific date or date range) on an employee\'s schedule.' .
            ' For full days off or vacations use amelia/manage-day-off; for partial-day hour blocks use' .
            ' amelia/manage-block-time. ALWAYS confirm the employee, dates, periods, and action before calling.',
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
        $properties = array();

        if (McpPermissions::isMultipleEmployeesAvailable()) {
            $properties['employeeId'] = array(
                'type'        => 'integer',
                'minimum'     => 1,
                'description' => 'Employee/provider ID (use amelia/list-employees to find IDs; defaults to your own ID when logged in as an employee).',
            );
        }

        $properties['action']       = array(
            'type'        => 'string',
            'enum'        => array('add', 'update', 'remove'),
            'description' => 'Operation to perform: "add" (default), "update", or "remove".',
        );
        $properties['specialDayId'] = array(
            'type'        => 'integer',
            'minimum'     => 1,
            'description' => 'Existing SpecialDay ID (use amelia/get-employee to inspect IDs; required when action is "update" or "remove").',
        );
        $properties['startDate']    = array(
            'type'        => 'string',
            'pattern'     => '^\d{4}-\d{2}-\d{2}$',
            'description' => 'Start date in YYYY-MM-DD format (required when action is "add").',
        );
        $properties['endDate']      = array(
            'type'        => 'string',
            'pattern'     => '^\d{4}-\d{2}-\d{2}$',
            'description' => 'Inclusive end date in YYYY-MM-DD format (defaults to startDate for a single special day).',
        );
        $periodProperties = array(
            'startTime'  => array(
                'type'        => 'string',
                'pattern'     => '^\d{2}:\d{2}(:\d{2})?$',
                'description' => 'Period start time in HH:MM or HH:MM:SS 24-hour format (e.g. "10:00").',
            ),
            'endTime'    => array(
                'type'        => 'string',
                'pattern'     => '^\d{2}:\d{2}(:\d{2})?$',
                'description' => 'Period end time in HH:MM or HH:MM:SS 24-hour format (must be after startTime, e.g. "14:00").',
            ),
            'serviceIds' => array(
                'type'        => 'array',
                'items'       => array('type' => 'integer', 'minimum' => 1),
                'description' => 'Optional service IDs available during this period (omit or pass [] for all employee services).',
            ),
        );

        if (McpPermissions::isLocationsAvailable()) {
            $periodProperties['locationIds'] = array(
                'type'        => 'array',
                'items'       => array('type' => 'integer', 'minimum' => 1),
                'description' => 'Optional location IDs for this period (omit or pass [] for the employee\'s default location).',
            );
        }

        $properties['periods'] = array(
            'type'        => 'array',
            'minItems'    => 1,
            'description' => 'Working periods for the special day (required when action is "add"; optional when action is "update").',
            'items'       => array(
                'type'                 => 'object',
                'properties'           => $periodProperties,
                'required'             => array('startTime', 'endTime'),
                'additionalProperties' => false,
            ),
        );

        return array(
            'type'                 => 'object',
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
                'action'       => array('type' => 'string', 'enum' => array('added', 'updated', 'removed')),
                'employeeId'   => array('type' => 'integer'),
                'specialDayId' => array('type' => array('integer', 'null')),
                'specialDays'  => array(
                    'type'  => 'array',
                    'items' => array(
                        'type'       => 'object',
                        'properties' => array(
                            'id'        => array('type' => 'integer'),
                            'startDate' => array('type' => 'string'),
                            'endDate'   => array('type' => 'string'),
                            'periods'   => array(
                                'type'  => 'array',
                                'items' => array(
                                    'type'       => 'object',
                                    'properties' => array(
                                        'id'          => array('type' => 'integer'),
                                        'startTime'   => array('type' => 'string'),
                                        'endTime'     => array('type' => 'string'),
                                        'serviceIds'  => array(
                                            'type'  => 'array',
                                            'items' => array('type' => 'integer'),
                                        ),
                                        'locationIds' => array(
                                            'type'  => 'array',
                                            'items' => array('type' => 'integer'),
                                        ),
                                    ),
                                ),
                            ),
                        ),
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
            $oldUser = $providerAS->getProviderWithServicesAndSchedule($resolvedId);
            if (!$oldUser instanceof Provider) {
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

        $providerAS->modifyPeriodsWithSingleLocationAfterFetch($oldUser->getSpecialDayList());

        $basePayload = $oldUser->toArray();
        // Omit weekDayList and dayOffList so UpdateProviderCommandHandler preserves live DB values.
        unset($basePayload['weekDayList'], $basePayload['dayOffList']);

        $mutation = self::buildSpecialDayMutation($basePayload, $input);
        if ($mutation instanceof WP_Error) {
            return $mutation;
        }

        $data = McpApplicationInvoker::invoke(
            UpdateProviderController::class,
            $mutation['payload'],
            array('id' => $resolvedId)
        );

        if ($data instanceof WP_Error) {
            return $data;
        }

        $oldIds = array();
        if (isset($basePayload['specialDayList']) && is_array($basePayload['specialDayList'])) {
            foreach ($basePayload['specialDayList'] as $existingItem) {
                if (is_array($existingItem) && isset($existingItem['id'])) {
                    $oldIds[McpDataHelper::toInt($existingItem['id'])] = true;
                }
            }
        }

        $data           = is_array($data) ? $data : array();
        $updatedUser    = isset($data['user']) && is_array($data['user']) ? $data['user'] : array();
        $rawSpecialDays = isset($updatedUser['specialDayList']) && is_array($updatedUser['specialDayList'])
            ? $updatedUser['specialDayList']
            : array();
        $projected      = self::projectSpecialDays($rawSpecialDays);

        $affectedId = isset($input['specialDayId']) ? McpDataHelper::toNullableId($input['specialDayId']) : null;
        if ($mutation['pastTenseAction'] === 'added') {
            $affectedId = null;
            foreach ($projected as $projItem) {
                $projId = isset($projItem['id']) ? (int) $projItem['id'] : 0;
                if ($projId > 0 && !isset($oldIds[$projId])) {
                    $affectedId = $projId;
                }
            }
        }

        return array(
            'action'       => $mutation['pastTenseAction'],
            'employeeId'   => $resolvedId,
            'specialDayId' => $affectedId,
            'specialDays'  => $projected,
        );
    }

    public function checkPermission(): bool
    {
        return McpPermissions::canConfigureSpecialDays();
    }

    /**
     * @param array<string, mixed> $basePayload
     * @param array<string, mixed> $input
     * @return array{payload: array<string, mixed>, pastTenseAction: string}|WP_Error
     */
    public static function buildSpecialDayMutation(array $basePayload, array $input)
    {
        $action = isset($input['action']) && McpDataHelper::toString($input['action']) !== ''
            ? McpDataHelper::toString($input['action'])
            : 'add';

        if (!in_array($action, array('add', 'update', 'remove'), true)) {
            return new WP_Error(
                'amelia_invalid_special_day',
                __('action must be "add", "update", or "remove".', 'ameliabooking'),
                array('status' => 400)
            );
        }

        $existingList = array();
        $existingById = array();
        if (isset($basePayload['specialDayList']) && is_array($basePayload['specialDayList'])) {
            foreach ($basePayload['specialDayList'] as $item) {
                if (!is_array($item)) {
                    continue;
                }
                $normalized     = self::normalizeStoredSpecialDay($item);
                $existingList[] = $normalized;
                if ($normalized['id'] > 0) {
                    $existingById[$normalized['id']] = $normalized;
                }
            }
        }

        $tz      = wp_timezone();
        $payload = $basePayload;

        if ($action === 'remove') {
            $specialDayId = isset($input['specialDayId']) ? McpDataHelper::toInt($input['specialDayId']) : 0;
            if ($specialDayId <= 0 || !isset($existingById[$specialDayId])) {
                return new WP_Error(
                    'amelia_not_found',
                    __('Valid existing specialDayId is required when action is "remove".', 'ameliabooking'),
                    array('status' => 404)
                );
            }

            $remaining = array();
            foreach ($existingList as $existingItem) {
                if ($existingItem['id'] !== $specialDayId) {
                    $remaining[] = $existingItem;
                }
            }

            $payload['specialDayList']        = $remaining;
            $payload['removedSpecialDayList'] = array($existingById[$specialDayId]);

            return array(
                'payload'         => $payload,
                'pastTenseAction' => 'removed',
            );
        }

        if ($action === 'update') {
            $specialDayId = isset($input['specialDayId']) ? McpDataHelper::toInt($input['specialDayId']) : 0;
            if ($specialDayId <= 0 || !isset($existingById[$specialDayId])) {
                return new WP_Error(
                    'amelia_not_found',
                    __('Valid existing specialDayId is required when action is "update".', 'ameliabooking'),
                    array('status' => 404)
                );
            }

            $current   = $existingById[$specialDayId];
            $startDate = array_key_exists('startDate', $input)
                ? sanitize_text_field(trim(McpDataHelper::toString($input['startDate'])))
                : $current['startDate'];
            $endDate   = array_key_exists('endDate', $input)
                ? sanitize_text_field(trim(McpDataHelper::toString($input['endDate'])))
                : $current['endDate'];

            $startDt = McpDataHelper::parseDateTime($startDate, 'Y-m-d', $tz);
            $endDt   = McpDataHelper::parseDateTime($endDate, 'Y-m-d', $tz);
            if ($startDt === null || $endDt === null || $startDt > $endDt) {
                return new WP_Error(
                    'amelia_invalid_special_day',
                    __('Valid startDate (YYYY-MM-DD) and endDate >= startDate are required.', 'ameliabooking'),
                    array('status' => 400)
                );
            }

            $periodList = $current['periodList'];
            if (array_key_exists('periods', $input)) {
                $parsedPeriods = self::parsePeriodsInput($input['periods']);
                if ($parsedPeriods instanceof WP_Error) {
                    return $parsedPeriods;
                }
                $periodList = $parsedPeriods;
            }

            if (empty($periodList)) {
                return new WP_Error(
                    'amelia_invalid_special_day',
                    __('At least one working period is required for a special day.', 'ameliabooking'),
                    array('status' => 400)
                );
            }

            $updatedList = array();
            foreach ($existingList as $existingItem) {
                if ($existingItem['id'] === $specialDayId) {
                    $updatedList[] = array(
                        'id'         => $specialDayId,
                        'startDate'  => $startDate,
                        'endDate'    => $endDate,
                        'periodList' => $periodList,
                    );
                } else {
                    $updatedList[] = $existingItem;
                }
            }

            $payload['specialDayList'] = $updatedList;

            return array(
                'payload'         => $payload,
                'pastTenseAction' => 'updated',
            );
        }

        // action === 'add'
        $startDate = isset($input['startDate'])
            ? sanitize_text_field(trim(McpDataHelper::toString($input['startDate'])))
            : '';
        $endDate   = isset($input['endDate']) && trim(McpDataHelper::toString($input['endDate'])) !== ''
            ? sanitize_text_field(trim(McpDataHelper::toString($input['endDate'])))
            : $startDate;

        $startDt = McpDataHelper::parseDateTime($startDate, 'Y-m-d', $tz);
        $endDt   = McpDataHelper::parseDateTime($endDate, 'Y-m-d', $tz);
        if ($startDt === null || $endDt === null || $startDt > $endDt) {
            return new WP_Error(
                'amelia_invalid_special_day',
                __('Valid startDate (YYYY-MM-DD) and optional endDate >= startDate are required.', 'ameliabooking'),
                array('status' => 400)
            );
        }

        $parsedPeriods = self::parsePeriodsInput(isset($input['periods']) ? $input['periods'] : null);
        if ($parsedPeriods instanceof WP_Error) {
            return $parsedPeriods;
        }

        $existingList[] = array(
            'startDate'  => $startDate,
            'endDate'    => $endDate,
            'periodList' => $parsedPeriods,
        );

        $payload['specialDayList'] = $existingList;

        return array(
            'payload'         => $payload,
            'pastTenseAction' => 'added',
        );
    }

    /**
     * @param mixed $rawPeriods
     * @return array<int, array<string, mixed>>|WP_Error
     */
    private static function parsePeriodsInput($rawPeriods)
    {
        if (!is_array($rawPeriods) || empty($rawPeriods)) {
            return new WP_Error(
                'amelia_invalid_special_day',
                __('At least one working period with startTime and endTime is required.', 'ameliabooking'),
                array('status' => 400)
            );
        }

        $periods = array();
        foreach ($rawPeriods as $period) {
            if (!is_array($period)) {
                return new WP_Error(
                    'amelia_invalid_special_day',
                    __('Each period must be an object with startTime and endTime.', 'ameliabooking'),
                    array('status' => 400)
                );
            }

            $startTime = self::normalizeTimeToHms(isset($period['startTime']) ? $period['startTime'] : '', false);
            $endTime   = self::normalizeTimeToHms(isset($period['endTime']) ? $period['endTime'] : '', true);

            if ($startTime === null || $endTime === null || $startTime >= $endTime) {
                return new WP_Error(
                    'amelia_invalid_special_day',
                    __('Each period requires valid startTime and endTime (HH:MM or HH:MM:SS) with endTime after startTime.', 'ameliabooking'),
                    array('status' => 400)
                );
            }

            $periodServiceList = array();
            if (isset($period['serviceIds']) && is_array($period['serviceIds'])) {
                foreach ($period['serviceIds'] as $serviceId) {
                    $id = McpDataHelper::toInt($serviceId);
                    if ($id > 0) {
                        $periodServiceList[] = array('serviceId' => $id);
                    }
                }
            }

            $periodLocationList = array();
            if (isset($period['locationIds']) && is_array($period['locationIds']) && !empty($period['locationIds'])) {
                if (!McpPermissions::isLocationsAvailable()) {
                    return new WP_Error(
                        'amelia_feature_unavailable',
                        __('Locations are not available in your current Amelia plan.', 'ameliabooking'),
                        array('status' => 403)
                    );
                }

                foreach ($period['locationIds'] as $locationId) {
                    $id = McpDataHelper::toInt($locationId);
                    if ($id > 0) {
                        $periodLocationList[] = array('locationId' => $id);
                    }
                }
            }

            $periods[] = array(
                'startTime'          => $startTime,
                'endTime'            => $endTime,
                'locationId'         => null,
                'periodServiceList'  => $periodServiceList,
                'periodLocationList' => $periodLocationList,
            );
        }

        return $periods;
    }

    /**
     * @param mixed $rawTime
     */
    private static function normalizeTimeToHms($rawTime, bool $allowMidnightEnd = false): ?string
    {
        $value = trim(McpDataHelper::toString($rawTime));
        if ($value === '') {
            return null;
        }

        if (preg_match('/^(\d{2}):(\d{2})$/', $value, $matches)) {
            $value = $matches[1] . ':' . $matches[2] . ':00';
        } elseif (!preg_match('/^(\d{2}):(\d{2}):(\d{2})$/', $value)) {
            return null;
        }

        $parts  = explode(':', $value);
        $hour   = (int) $parts[0];
        $minute = (int) $parts[1];
        $second = (int) $parts[2];

        if ($allowMidnightEnd && $hour === 24 && $minute === 0 && $second === 0) {
            return '24:00:00';
        }

        if ($hour < 0 || $hour > 23 || $minute < 0 || $minute > 59 || $second < 0 || $second > 59) {
            return null;
        }

        return sprintf('%02d:%02d:%02d', $hour, $minute, $second);
    }

    /**
     * @param array<string, mixed> $item
     * @return array{id: int, startDate: string, endDate: string, periodList: array<int, array<string, mixed>>}
     */
    private static function normalizeStoredSpecialDay(array $item): array
    {
        $periods = array();
        if (isset($item['periodList']) && is_array($item['periodList'])) {
            foreach ($item['periodList'] as $period) {
                if (!is_array($period)) {
                    continue;
                }

                $startTime = self::normalizeTimeToHms(isset($period['startTime']) ? $period['startTime'] : '', false);
                $endTime   = self::normalizeTimeToHms(isset($period['endTime']) ? $period['endTime'] : '', true);
                if ($startTime === null || $endTime === null) {
                    continue;
                }

                $periodServices = array();
                if (isset($period['periodServiceList']) && is_array($period['periodServiceList'])) {
                    foreach ($period['periodServiceList'] as $ps) {
                        if (!is_array($ps) || empty($ps['serviceId'])) {
                            continue;
                        }
                        $entry = array('serviceId' => McpDataHelper::toInt($ps['serviceId']));
                        if (!empty($ps['id'])) {
                            $entry['id'] = McpDataHelper::toInt($ps['id']);
                        }
                        $periodServices[] = $entry;
                    }
                }

                $periodLocations = array();
                if (isset($period['periodLocationList']) && is_array($period['periodLocationList'])) {
                    foreach ($period['periodLocationList'] as $pl) {
                        if (!is_array($pl) || empty($pl['locationId'])) {
                            continue;
                        }
                        $entry = array('locationId' => McpDataHelper::toInt($pl['locationId']));
                        if (!empty($pl['id'])) {
                            $entry['id'] = McpDataHelper::toInt($pl['id']);
                        }
                        $periodLocations[] = $entry;
                    }
                }

                if (empty($periodLocations) && !empty($period['locationId'])) {
                    $periodLocations[] = array('locationId' => McpDataHelper::toInt($period['locationId']));
                }

                $normalizedPeriod = array(
                    'startTime'          => $startTime,
                    'endTime'            => $endTime,
                    'locationId'         => null,
                    'periodServiceList'  => $periodServices,
                    'periodLocationList' => $periodLocations,
                );

                if (!empty($period['id'])) {
                    $normalizedPeriod['id'] = McpDataHelper::toInt($period['id']);
                }

                $periods[] = $normalizedPeriod;
            }
        }

        return array(
            'id'         => isset($item['id']) ? McpDataHelper::toInt($item['id']) : 0,
            'startDate'  => substr(self::extractDateString(isset($item['startDate']) ? $item['startDate'] : ''), 0, 10),
            'endDate'    => substr(self::extractDateString(isset($item['endDate']) ? $item['endDate'] : ''), 0, 10),
            'periodList' => $periods,
        );
    }

    /**
     * @param mixed $raw
     */
    private static function extractDateString($raw): string
    {
        if (is_array($raw) && isset($raw['date'])) {
            return McpDataHelper::toString($raw['date']);
        }

        return McpDataHelper::toString($raw);
    }

    /**
     * @param mixed $rawSpecialDays
     * @return array<int, array<string, mixed>>
     */
    public static function projectSpecialDays($rawSpecialDays): array
    {
        return McpDataHelper::mapList($rawSpecialDays, static function ($item) {
            $normalized = self::normalizeStoredSpecialDay($item);
            $periods    = array();

            foreach ($normalized['periodList'] as $period) {
                $serviceIds = array();
                if (isset($period['periodServiceList']) && is_array($period['periodServiceList'])) {
                    foreach ($period['periodServiceList'] as $ps) {
                        if (is_array($ps) && !empty($ps['serviceId'])) {
                            $serviceIds[] = McpDataHelper::toInt($ps['serviceId']);
                        }
                    }
                }

                $locationIds = array();
                if (isset($period['periodLocationList']) && is_array($period['periodLocationList'])) {
                    foreach ($period['periodLocationList'] as $pl) {
                        if (is_array($pl) && !empty($pl['locationId'])) {
                            $locationIds[] = McpDataHelper::toInt($pl['locationId']);
                        }
                    }
                }

                $periods[] = array(
                    'id'          => isset($period['id']) ? McpDataHelper::toInt($period['id']) : 0,
                    'startTime'   => substr(McpDataHelper::toString($period['startTime']), 0, 5),
                    'endTime'     => substr(McpDataHelper::toString($period['endTime']), 0, 5),
                    'serviceIds'  => $serviceIds,
                    'locationIds' => $locationIds,
                );
            }

            return array(
                'id'        => $normalized['id'],
                'startDate' => $normalized['startDate'],
                'endDate'   => $normalized['endDate'],
                'periods'   => $periods,
            );
        });
    }
}
