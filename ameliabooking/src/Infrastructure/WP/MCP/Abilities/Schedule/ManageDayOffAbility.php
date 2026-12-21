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

class ManageDayOffAbility extends AbstractAmeliaAbility
{
    public function getName(): string
    {
        return 'amelia/manage-day-off';
    }

    protected function getLabel(): string
    {
        return __('Manage Employee Day Off / Vacation', 'ameliabooking');
    }

    protected function getDescription(): string
    {
        return __(
            'Use when the user wants to add, update, or remove a full-day off, vacation range, or recurring' .
            ' annual holiday on an employee\'s schedule (for partial-day hour blocks, use amelia/manage-block-time).' .
            ' ALWAYS confirm the employee, dates, and action with the user before calling.',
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
        $properties['dayOffId']     = array(
            'type'        => 'integer',
            'minimum'     => 1,
            'description' => 'Existing DayOff ID (required when action is "update" or "remove").',
        );
        $properties['name']         = array(
            'type'        => 'string',
            'description' => 'Label for the day off or vacation (e.g. "Annual Leave", "Public Holiday"; required when action is "add").',
        );
        $properties['startDate']    = array(
            'type'        => 'string',
            'pattern'     => '^\d{4}-\d{2}-\d{2}$',
            'description' => 'Start date in YYYY-MM-DD format (required when action is "add").',
        );
        $properties['endDate']      = array(
            'type'        => 'string',
            'pattern'     => '^\d{4}-\d{2}-\d{2}$',
            'description' => 'Inclusive end date in YYYY-MM-DD format (defaults to startDate for a single day off).',
        );
        $properties['repeatYearly'] = array(
            'type'        => 'boolean',
            'description' => 'Whether this day off repeats every year on the same dates. Default: false.',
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
                'action'     => array('type' => 'string', 'enum' => array('added', 'updated', 'removed')),
                'employeeId' => array('type' => 'integer'),
                'dayOffId'   => array('type' => array('integer', 'null')),
                'daysOff'    => array(
                    'type'  => 'array',
                    'items' => array(
                        'type'       => 'object',
                        'properties' => array(
                            'id'           => array('type' => 'integer'),
                            'name'         => array('type' => 'string'),
                            'startDate'    => array('type' => 'string'),
                            'endDate'      => array('type' => 'string'),
                            'repeatYearly' => array('type' => 'boolean'),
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

        $basePayload = $oldUser->toArray();
        // Omit schedule lists so UpdateProviderCommandHandler preserves live DB week/special days.
        unset($basePayload['weekDayList'], $basePayload['specialDayList']);

        $mutation = self::buildDayOffMutation($basePayload, $input);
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
        if (isset($basePayload['dayOffList']) && is_array($basePayload['dayOffList'])) {
            foreach ($basePayload['dayOffList'] as $existingItem) {
                if (is_array($existingItem) && isset($existingItem['id'])) {
                    $oldIds[McpDataHelper::toInt($existingItem['id'])] = true;
                }
            }
        }

        $data        = is_array($data) ? $data : array();
        $updatedUser = isset($data['user']) && is_array($data['user']) ? $data['user'] : array();
        $rawDaysOff  = isset($updatedUser['dayOffList']) && is_array($updatedUser['dayOffList'])
            ? $updatedUser['dayOffList']
            : array();
        $projected   = self::projectDaysOff($rawDaysOff);

        $affectedId = isset($input['dayOffId']) ? McpDataHelper::toNullableId($input['dayOffId']) : null;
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
            'action'     => $mutation['pastTenseAction'],
            'employeeId' => $resolvedId,
            'dayOffId'   => $affectedId,
            'daysOff'    => $projected,
        );
    }

    public function checkPermission(): bool
    {
        return McpPermissions::canConfigureDaysOff();
    }

    /**
     * @param array<string, mixed> $basePayload
     * @param array<string, mixed> $input
     * @return array{payload: array<string, mixed>, pastTenseAction: string}|WP_Error
     */
    public static function buildDayOffMutation(array $basePayload, array $input)
    {
        $action = isset($input['action']) && McpDataHelper::toString($input['action']) !== ''
            ? McpDataHelper::toString($input['action'])
            : 'add';

        if (!in_array($action, array('add', 'update', 'remove'), true)) {
            return new WP_Error(
                'amelia_invalid_day_off',
                __('action must be "add", "update", or "remove".', 'ameliabooking'),
                array('status' => 400)
            );
        }

        $existingById = array();
        if (isset($basePayload['dayOffList']) && is_array($basePayload['dayOffList'])) {
            foreach ($basePayload['dayOffList'] as $item) {
                if (is_array($item) && isset($item['id'])) {
                    $existingById[McpDataHelper::toInt($item['id'])] = $item;
                }
            }
        }

        $tz      = wp_timezone();
        $payload = $basePayload;

        if ($action === 'remove') {
            $dayOffId = isset($input['dayOffId']) ? McpDataHelper::toInt($input['dayOffId']) : 0;
            if ($dayOffId <= 0 || !isset($existingById[$dayOffId])) {
                return new WP_Error(
                    'amelia_not_found',
                    __('Valid existing dayOffId is required when action is "remove".', 'ameliabooking'),
                    array('status' => 404)
                );
            }

            $payload['dayOffList']        = array();
            $payload['removedDayOffList'] = array(self::normalizeStoredDayOff($existingById[$dayOffId]));

            return array(
                'payload'         => $payload,
                'pastTenseAction' => 'removed',
            );
        }

        if ($action === 'update') {
            $dayOffId = isset($input['dayOffId']) ? McpDataHelper::toInt($input['dayOffId']) : 0;
            if ($dayOffId <= 0 || !isset($existingById[$dayOffId])) {
                return new WP_Error(
                    'amelia_not_found',
                    __('Valid existing dayOffId is required when action is "update".', 'ameliabooking'),
                    array('status' => 404)
                );
            }

            $current   = self::normalizeStoredDayOff($existingById[$dayOffId]);
            $name      = array_key_exists('name', $input)
                ? sanitize_text_field(trim(McpDataHelper::toString($input['name'])))
                : $current['name'];
            $startDate = array_key_exists('startDate', $input)
                ? sanitize_text_field(trim(McpDataHelper::toString($input['startDate'])))
                : $current['startDate'];
            $endDate   = array_key_exists('endDate', $input)
                ? sanitize_text_field(trim(McpDataHelper::toString($input['endDate'])))
                : $current['endDate'];
            $repeat    = array_key_exists('repeatYearly', $input)
                ? (McpDataHelper::toBool($input['repeatYearly']) ? 1 : 0)
                : $current['repeat'];

            $startDt = McpDataHelper::parseDateTime($startDate, 'Y-m-d', $tz);
            $endDt   = McpDataHelper::parseDateTime($endDate, 'Y-m-d', $tz);
            if ($name === '' || $startDt === null || $endDt === null || $startDt > $endDt) {
                return new WP_Error(
                    'amelia_invalid_day_off',
                    __('Valid name, startDate (YYYY-MM-DD), and endDate >= startDate are required.', 'ameliabooking'),
                    array('status' => 400)
                );
            }

            $payload['dayOffList'] = array(
                array(
                    'id'        => $dayOffId,
                    'name'      => $name,
                    'startDate' => $startDate,
                    'endDate'   => $endDate,
                    'repeat'    => $repeat,
                ),
            );

            return array(
                'payload'         => $payload,
                'pastTenseAction' => 'updated',
            );
        }

        // action === 'add'
        $name      = isset($input['name']) ? sanitize_text_field(trim(McpDataHelper::toString($input['name']))) : '';
        $startDate = isset($input['startDate']) ? sanitize_text_field(trim(McpDataHelper::toString($input['startDate']))) : '';
        $endDate   = isset($input['endDate']) && trim(McpDataHelper::toString($input['endDate'])) !== ''
            ? sanitize_text_field(trim(McpDataHelper::toString($input['endDate'])))
            : $startDate;
        $repeat    = isset($input['repeatYearly']) && McpDataHelper::toBool($input['repeatYearly']) ? 1 : 0;

        $startDt = McpDataHelper::parseDateTime($startDate, 'Y-m-d', $tz);
        $endDt   = McpDataHelper::parseDateTime($endDate, 'Y-m-d', $tz);
        if ($name === '' || $startDt === null || $endDt === null || $startDt > $endDt) {
            return new WP_Error(
                'amelia_invalid_day_off',
                __('Valid name, startDate (YYYY-MM-DD), and optional endDate >= startDate are required.', 'ameliabooking'),
                array('status' => 400)
            );
        }

        $payload['dayOffList'] = array(
            array(
                'name'      => $name,
                'startDate' => $startDate,
                'endDate'   => $endDate,
                'repeat'    => $repeat,
            ),
        );

        return array(
            'payload'         => $payload,
            'pastTenseAction' => 'added',
        );
    }

    /**
     * @param array<string, mixed> $item
     * @return array{id: int, name: string, startDate: string, endDate: string, repeat: int}
     */
    private static function normalizeStoredDayOff(array $item): array
    {
        return array(
            'id'        => isset($item['id']) ? McpDataHelper::toInt($item['id']) : 0,
            'name'      => isset($item['name']) ? McpDataHelper::toString($item['name']) : '',
            'startDate' => substr(self::extractDateString(isset($item['startDate']) ? $item['startDate'] : ''), 0, 10),
            'endDate'   => substr(self::extractDateString(isset($item['endDate']) ? $item['endDate'] : ''), 0, 10),
            'repeat'    => isset($item['repeat']) && McpDataHelper::toBool($item['repeat']) ? 1 : 0,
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
     * @param mixed $rawDaysOff
     * @return array<int, array<string, mixed>>
     */
    public static function projectDaysOff($rawDaysOff): array
    {
        return McpDataHelper::mapList($rawDaysOff, static function ($item) {
            $normalized = self::normalizeStoredDayOff($item);

            return array(
                'id'           => $normalized['id'],
                'name'         => $normalized['name'],
                'startDate'    => $normalized['startDate'],
                'endDate'      => $normalized['endDate'],
                'repeatYearly' => $normalized['repeat'] === 1,
            );
        });
    }
}
