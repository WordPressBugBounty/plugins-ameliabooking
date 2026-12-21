<?php

/**
 * @copyright © Melograno Ventures. All rights reserved.
 * @licence   See LICENCE.md for license details.
 */

declare(strict_types=1);

namespace AmeliaBooking\Infrastructure\WP\MCP\Abilities\Schedule;

use AmeliaBooking\Application\Controller\Calendar\ManageCalendarBlockTimeController;
use AmeliaBooking\Domain\Common\Exceptions\InvalidArgumentException;
use AmeliaBooking\Infrastructure\Common\Exceptions\NotFoundException;
use AmeliaBooking\Infrastructure\WP\MCP\Abilities\AbstractAmeliaAbility;
use AmeliaBooking\Infrastructure\WP\MCP\Abilities\Service\AddServiceAbility;
use AmeliaBooking\Infrastructure\WP\MCP\Support\McpApplicationInvoker;
use AmeliaBooking\Infrastructure\WP\MCP\Support\McpDataHelper;
use AmeliaBooking\Infrastructure\WP\MCP\Support\McpPermissions;
use Throwable;
use WP_Error;

class ManageBlockTimeAbility extends AbstractAmeliaAbility
{
    public function getName(): string
    {
        return 'amelia/manage-block-time';
    }

    protected function getLabel(): string
    {
        return __('Manage Block Time', 'ameliabooking');
    }

    protected function getDescription(): string
    {
        return __(
            'Use when the user wants to block calendar time (break, meeting, personal time off) or edit an existing' .
            ' block time. Provide employeeIds to block specific employees, or set blockAllEmployees=true to block' .
            ' all employees globally. ALWAYS confirm employee(s), startDateTime, and endDateTime with the user before calling.',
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
        return array(
            'type'                 => 'object',
            'properties'           => array(
                'blockTimeId'       => array(
                    'type'        => 'integer',
                    'minimum'     => 1,
                    'description' => 'Optional existing BlockTime ID to update (use amelia/list-block-times to find IDs).' .
                        ' Omit when creating a new block time.',
                ),
                'name'              => array(
                    'type'        => 'string',
                    'description' => 'Reason or label for the blocked time (required, e.g. "Staff Meeting" or "Lunch Break").',
                ),
                'startDateTime'     => array(
                    'type'        => 'string',
                    'pattern'     => '^\d{4}-\d{2}-\d{2} \d{2}:\d{2}$',
                    'description' => 'Block start date and time in YYYY-MM-DD HH:mm format (required).',
                ),
                'endDateTime'       => array(
                    'type'        => 'string',
                    'pattern'     => '^\d{4}-\d{2}-\d{2} \d{2}:\d{2}$',
                    'description' => 'Block end date and time in YYYY-MM-DD HH:mm format (required, must be after startDateTime).',
                ),
                'employeeIds'       => array(
                    'type'        => 'array',
                    'items'       => array('type' => 'integer'),
                    'description' => 'Employee IDs whose calendars should be blocked (use amelia/list-employees to find IDs).',
                ),
                'blockAllEmployees' => array(
                    'type'        => 'boolean',
                    'description' => 'Set true to block ALL employees globally (only when confirmed by the user). Default: false.',
                ),
            ),
            'required'             => array('name', 'startDateTime', 'endDateTime'),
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
                'action'            => array('type' => 'string', 'enum' => array('created', 'updated')),
                'blockTimeId'       => array('type' => array('integer', 'null')),
                'blockTimeIds'      => array(
                    'type'        => 'array',
                    'items'       => array('type' => 'integer'),
                    'description' => 'IDs of the saved block times (one per blocked employee).',
                ),
                'name'              => array('type' => 'string'),
                'startDateTime'     => array('type' => 'string'),
                'endDateTime'       => array('type' => 'string'),
                'employeeIds'       => array('type' => 'array', 'items' => array('type' => 'integer')),
                'blockAllEmployees' => array('type' => 'boolean'),
            ),
        );
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>|WP_Error
     */
    public function execute(array $input)
    {
        $payload = self::buildBlockTimePayload($input);
        if ($payload instanceof WP_Error) {
            return $payload;
        }

        $blockTimeId = $payload['blockTimeId'];
        if ($blockTimeId !== null) {
            try {
                McpApplicationInvoker::getContainer()
                    ->get('domain.schedule.dayOff.repository')
                    ->getBlockTimeById($blockTimeId);
            } catch (InvalidArgumentException | NotFoundException $e) {
                return new WP_Error(
                    'amelia_not_found',
                    sprintf(
                        /* translators: %d: block time ID */
                        __('Block time ID %d not found. Use amelia/list-block-times to find valid IDs.', 'ameliabooking'),
                        $blockTimeId
                    ),
                    array('status' => 404)
                );
            }
        }

        if (!$payload['blockAllEmployees'] && $payload['employeeIds'] !== array()) {
            try {
                $unknownEmployees = AddServiceAbility::findUnknownProviderIds($payload['employeeIds']);
            } catch (Throwable $e) {
                return McpApplicationInvoker::commandFailed($e);
            }
            if ($unknownEmployees !== array()) {
                return new WP_Error(
                    'amelia_invalid_block_time',
                    sprintf(
                        /* translators: %s: comma-separated IDs */
                        __('These employee IDs are not employees: %s. Use amelia/list-employees to find valid IDs.', 'ameliabooking'),
                        implode(', ', $unknownEmployees)
                    ),
                    array('status' => 400)
                );
            }
        }

        $result = McpApplicationInvoker::invoke(
            ManageCalendarBlockTimeController::class,
            $payload['body']
        );

        if ($result instanceof WP_Error) {
            return $result;
        }

        $savedIds = array();
        if (is_array($result) && isset($result['blockTimeIds']) && is_array($result['blockTimeIds'])) {
            foreach ($result['blockTimeIds'] as $savedId) {
                $savedId = McpDataHelper::toInt($savedId);
                if ($savedId > 0) {
                    $savedIds[] = $savedId;
                }
            }
        }

        return array(
            'action'            => $blockTimeId !== null ? 'updated' : 'created',
            'blockTimeId'       => $blockTimeId !== null ? $blockTimeId : ($savedIds !== array() ? $savedIds[0] : null),
            'blockTimeIds'      => $savedIds !== array() ? $savedIds : ($blockTimeId !== null ? array($blockTimeId) : array()),
            'name'              => $payload['body']['name'],
            'startDateTime'     => $payload['body']['startDateTime'],
            'endDateTime'       => $payload['body']['endDateTime'],
            'employeeIds'       => $payload['employeeIds'],
            'blockAllEmployees' => $payload['blockAllEmployees'],
        );
    }

    public function checkPermission(): bool
    {
        return McpPermissions::canManageBlockTime();
    }

    /**
     * @param array<string, mixed> $input
     * @return array{body: array<string, mixed>, blockTimeId: int|null, employeeIds: array<int, int>, blockAllEmployees: bool}|WP_Error
     */
    public static function buildBlockTimePayload(array $input)
    {
        $name          = isset($input['name']) ? sanitize_text_field(McpDataHelper::toString($input['name'])) : '';
        $startDateTime = isset($input['startDateTime'])
            ? sanitize_text_field(McpDataHelper::toString($input['startDateTime']))
            : '';
        $endDateTime   = isset($input['endDateTime'])
            ? sanitize_text_field(McpDataHelper::toString($input['endDateTime']))
            : '';

        $tz      = wp_timezone();
        $startDt = McpDataHelper::parseDateTime($startDateTime, 'Y-m-d H:i', $tz);
        $endDt   = McpDataHelper::parseDateTime($endDateTime, 'Y-m-d H:i', $tz);

        if ($name === '' || $startDt === null || $endDt === null || $startDt >= $endDt) {
            return new WP_Error(
                'amelia_invalid_block_time',
                __('Valid name, startDateTime, and endDateTime (YYYY-MM-DD HH:mm with startDateTime < endDateTime) are required.', 'ameliabooking'),
                array('status' => 400)
            );
        }

        if (isset($input['employeeIds']) && is_array($input['employeeIds'])) {
            foreach ($input['employeeIds'] as $rawEmployeeId) {
                if (McpDataHelper::toInt($rawEmployeeId, 0) <= 0) {
                    return new WP_Error(
                        'amelia_invalid_block_time',
                        __('employeeIds must contain only positive employee IDs. Use amelia/list-employees to find valid IDs.', 'ameliabooking'),
                        array('status' => 400)
                    );
                }
            }
        }

        $employeeIds       = isset($input['employeeIds']) ? McpDataHelper::toPositiveIntList($input['employeeIds']) : array();
        $blockAllEmployees = isset($input['blockAllEmployees']) ? McpDataHelper::toBool($input['blockAllEmployees']) : false;

        if (McpPermissions::isProvider()) {
            if ($blockAllEmployees) {
                return new WP_Error(
                    'amelia_forbidden',
                    __('Employees can only block their own schedule, not all employees.', 'ameliabooking'),
                    array('status' => 403)
                );
            }

            $currentProviderId = McpPermissions::getCurrentAmeliaUserId();
            if ($employeeIds === array() && $currentProviderId !== null) {
                $employeeIds = array($currentProviderId);
            }
        }

        if ($employeeIds === array() && !$blockAllEmployees) {
            return new WP_Error(
                'amelia_invalid_block_time',
                __('Specify employeeIds[] to block specific staff, or set blockAllEmployees=true after confirming with the user.', 'ameliabooking'),
                array('status' => 400)
            );
        }

        $blockTimeId = isset($input['blockTimeId']) ? McpDataHelper::toNullableId($input['blockTimeId']) : null;
        if ($blockTimeId !== null && count($employeeIds) > 1) {
            return new WP_Error(
                'amelia_invalid_block_time',
                __('When updating an existing blockTimeId, pass at most one employeeId (or blockAllEmployees=true).', 'ameliabooking'),
                array('status' => 400)
            );
        }

        $body = array(
            'name'          => $name,
            'startDateTime' => $startDateTime,
            'endDateTime'   => $endDateTime,
            'employeeIds'   => $blockAllEmployees ? array() : $employeeIds,
        );

        if ($blockTimeId !== null) {
            $body['id'] = $blockTimeId;
        }

        return array(
            'body'              => $body,
            'blockTimeId'       => $blockTimeId,
            'employeeIds'       => $blockAllEmployees ? array() : $employeeIds,
            'blockAllEmployees' => $blockAllEmployees,
        );
    }
}
