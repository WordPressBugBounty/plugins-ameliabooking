<?php

/**
 * @copyright © Melograno Ventures. All rights reserved.
 * @licence   See LICENCE.md for license details.
 */

declare(strict_types=1);

namespace AmeliaBooking\Infrastructure\WP\MCP\Abilities\Employee;

use AmeliaBooking\Application\Controller\User\Provider\UpdateProviderController;
use AmeliaBooking\Domain\Entity\User\Provider;
use AmeliaBooking\Domain\Factory\User\UserFactory;
use AmeliaBooking\Infrastructure\Common\Exceptions\NotFoundException;
use AmeliaBooking\Infrastructure\WP\MCP\Abilities\AbstractAmeliaAbility;
use AmeliaBooking\Infrastructure\WP\MCP\Support\McpApplicationInvoker;
use AmeliaBooking\Infrastructure\WP\MCP\Support\McpDataHelper;
use AmeliaBooking\Infrastructure\WP\MCP\Support\McpPermissions;
use Throwable;
use WP_Error;

class UpdateEmployeeScheduleAbility extends AbstractAmeliaAbility
{
    public function getName(): string
    {
        return 'amelia/update-employee-schedule';
    }

    protected function getLabel(): string
    {
        return __('Update Employee Working Hours', 'ameliabooking');
    }

    protected function getDescription(): string
    {
        return __(
            'Use when the user wants to update an employee\'s weekly working hours, shifts, or breaks.' .
            ' Replaces the employee\'s weekly schedule with the provided workSchedule while preserving all' .
            ' existing profile details, assigned services, days off, and special days. ALWAYS confirm the full' .
            ' weekly working days and hours with the user before calling.',
            'ameliabooking'
        );
    }

    protected function getCategory(): string
    {
        return self::CATEGORY_WRITE;
    }

    protected function isIdempotent(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    protected function getInputSchema(): array
    {
        $properties = array();
        $required   = array('workSchedule');

        if (McpPermissions::isMultipleEmployeesAvailable()) {
            $properties['employeeId'] = array(
                'type'        => 'integer',
                'minimum'     => 1,
                'description' => 'Employee/provider ID to update (use amelia/list-employees to find IDs; '
                    . 'defaults to your own ID when logged in as an employee).',
            );
        }

        $properties['workSchedule'] = array(
            'type'        => 'array',
            'description' => 'Complete weekly working days and shifts for this employee (days omitted from workSchedule become non-working days).',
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
                        'description' => 'Day of the week (Monday through Sunday), or pass dayIndex (1-7).',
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

        return array(
            'type'                 => 'object',
            'properties'           => $properties,
            'required'             => $required,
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
                'employeeId'  => array('type' => 'integer'),
                'workingDays' => array(
                    'type'  => 'array',
                    'items' => array(
                        'type'       => 'object',
                        'properties' => array(
                            'dayIndex'     => array('type' => 'integer'),
                            'day'          => array('type' => 'string'),
                            'startTime'    => array('type' => 'string'),
                            'endTime'      => array('type' => 'string'),
                            'periodsCount' => array('type' => 'integer'),
                            'breaksCount'  => array('type' => 'integer'),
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
        $resolvedId = self::resolveTargetEmployeeId(isset($input['employeeId']) ? $input['employeeId'] : null);
        if ($resolvedId instanceof WP_Error) {
            return $resolvedId;
        }

        if (!isset($input['workSchedule']) || !is_array($input['workSchedule']) || $input['workSchedule'] === array()) {
            return new WP_Error(
                'amelia_invalid_schedule',
                __('Non-empty workSchedule[] array is required.', 'ameliabooking'),
                array('status' => 400)
            );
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

        /** @var \AmeliaBooking\Domain\ValueObjects\Number\Integer\Id|null $locationIdVo */
        $locationIdVo = $oldUser->getLocationId();
        $locationId   = $locationIdVo !== null ? (int) $locationIdVo->getValue() : null;
        $weekDayList = AddEmployeeAbility::buildWeekDayListFromInput($input['workSchedule'], $locationId);
        if ($weekDayList instanceof WP_Error) {
            return $weekDayList;
        }

        /** @var Provider $detached */
        $detached = UserFactory::create($oldUser->toArray());
        $providerAS->modifyPeriodsWithSingleLocationAfterFetch($detached->getSpecialDayList());

        $payload                   = $oldUser->toArray();
        $payload['weekDayList']    = $weekDayList;
        $payload['specialDayList'] = $detached->getSpecialDayList()->toArray();
        $payload['dayOffList']     = array();

        $data = McpApplicationInvoker::invoke(
            UpdateProviderController::class,
            $payload,
            array('id' => $resolvedId)
        );

        if ($data instanceof WP_Error) {
            return $data;
        }

        return array(
            'employeeId'  => $resolvedId,
            'workingDays' => AddEmployeeAbility::summarizeWeekDayList($weekDayList),
        );
    }

    public function checkPermission(): bool
    {
        return McpPermissions::canConfigureSchedule();
    }

    /**
     * Resolve and authorize the target employee ID across Admin, Manager, Provider, and Lite single-employee setups.
     *
     * @param mixed $rawEmployeeId
     * @return int|WP_Error
     */
    public static function resolveTargetEmployeeId($rawEmployeeId)
    {
        $requestedId = $rawEmployeeId !== null ? McpDataHelper::toInt($rawEmployeeId, -1) : 0;
        if ($rawEmployeeId !== null && $requestedId <= 0) {
            return new WP_Error(
                'amelia_invalid_request',
                __('employeeId must be a positive integer.', 'ameliabooking'),
                array('status' => 400)
            );
        }

        if (McpPermissions::isProvider()) {
            $ownId = McpPermissions::getCurrentAmeliaUserId();
            if ($ownId === null) {
                return new WP_Error(
                    'amelia_forbidden',
                    __('Your WordPress account is not linked to an Amelia employee profile.', 'ameliabooking'),
                    array('status' => 403)
                );
            }

            if ($requestedId > 0 && $requestedId !== $ownId) {
                return new WP_Error(
                    'amelia_forbidden',
                    __('Employees can only access their own employee profile and schedule.', 'ameliabooking'),
                    array('status' => 403)
                );
            }

            return $ownId;
        }

        if ($requestedId > 0) {
            return $requestedId;
        }

        if (!McpPermissions::isMultipleEmployeesAvailable()) {
            try {
                $providers = McpApplicationInvoker::getContainer()
                    ->get('domain.users.providers.repository')
                    ->getFiltered(array(), 1);
                if ($providers && method_exists($providers, 'keys')) {
                    $keys = $providers->keys();
                    if (!empty($keys[0])) {
                        return (int) $keys[0];
                    }
                }
            } catch (Throwable $e) {
                // Fall through to validation error below.
            }
        }

        return new WP_Error(
            'amelia_invalid_request',
            __('employeeId (>0) is required. Use amelia/list-employees to find IDs.', 'ameliabooking'),
            array('status' => 400)
        );
    }
}
