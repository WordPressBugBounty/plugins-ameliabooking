<?php

/**
 * @copyright © Melograno Ventures. All rights reserved.
 * @licence   See LICENCE.md for license details.
 */

declare(strict_types=1);

namespace AmeliaBooking\Infrastructure\WP\MCP\Abilities\Schedule;

use AmeliaBooking\Domain\Collection\AbstractCollection;
use AmeliaBooking\Domain\Entity\User\AbstractUser;
use AmeliaBooking\Domain\ValueObjects\String\DayOffType;
use AmeliaBooking\Infrastructure\WP\MCP\Abilities\AbstractAmeliaAbility;
use AmeliaBooking\Infrastructure\WP\MCP\Support\McpApplicationInvoker;
use AmeliaBooking\Infrastructure\WP\MCP\Support\McpDataHelper;
use AmeliaBooking\Infrastructure\WP\MCP\Support\McpPermissions;
use WP_Error;

class ListBlockTimesAbility extends AbstractAmeliaAbility
{
    public function getName(): string
    {
        return 'amelia/list-block-times';
    }

    protected function getLabel(): string
    {
        return __('List Block Times', 'ameliabooking');
    }

    protected function getDescription(): string
    {
        return __(
            'Use when the user asks about blocked calendar times, staff unavailability windows, meetings, or time blocks.' .
            ' Returns blocked intervals with IDs, titles, start/end datetimes, and assigned employee (null = all employees).' .
            ' Defaults to today through 90 days ahead (max 180-day span) and supports pagination.',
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
        return array(
            'type'                 => 'object',
            'default'              => array(),
            'properties'           => array(
                'dates'       => array(
                    'type'        => 'array',
                    'items'       => array('type' => 'string'),
                    'maxItems'    => 2,
                    'description' => 'Optional date range as [startDate, endDate] in YYYY-MM-DD format.' .
                        ' Defaults to today through 90 days ahead (max 180 days).',
                ),
                'employeeIds' => array(
                    'type'        => 'array',
                    'items'       => array('type' => 'integer'),
                    'description' => 'Filter block times for specific employee IDs (also includes global all-employee blocks).',
                ),
                'limit'       => array(
                    'type'        => 'integer',
                    'minimum'     => 1,
                    'maximum'     => 500,
                    'description' => 'Items per page (default 25, max 500).',
                ),
                'page'        => array(
                    'type'        => 'integer',
                    'minimum'     => 1,
                    'description' => 'Page number (default 1).',
                ),
            ),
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
                'blockTimes'    => array(
                    'type'  => 'array',
                    'items' => array(
                        'type'       => 'object',
                        'properties' => array(
                            'id'            => array('type' => 'integer', 'description' => 'BlockTime ID'),
                            'name'          => array('type' => 'string'),
                            'employeeId'    => array(
                                'type'        => array('integer', 'null'),
                                'description' => 'Assigned employee ID, or null when blocking all employees',
                            ),
                            'employeeName'  => array('type' => array('string', 'null')),
                            'startDateTime' => array('type' => 'string', 'description' => 'YYYY-MM-DD HH:mm:ss'),
                            'endDateTime'   => array('type' => 'string', 'description' => 'YYYY-MM-DD HH:mm:ss'),
                        ),
                    ),
                ),
                'countFiltered' => array('type' => 'integer'),
            ),
        );
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>|WP_Error
     */
    public function execute(array $input)
    {
        $pagination = McpDataHelper::getListPaginationParams($input);
        $dates      = !empty($input['dates']) && is_array($input['dates']) ? array_values($input['dates']) : array();
        $range      = McpDataHelper::clampRange(
            isset($dates[0]) && is_string($dates[0]) ? $dates[0] : null,
            isset($dates[1]) && is_string($dates[1]) ? $dates[1] : null,
            McpDataHelper::DEFAULT_DATE_RANGE_DAYS,
            McpDataHelper::MAX_DATE_RANGE_DAYS,
            false
        );

        $criteria = array(
            'type'  => DayOffType::BLOCK_TIME,
            'dates' => $range,
        );

        $container   = McpApplicationInvoker::getContainer();
        $currentUser = $container->get('logged.in.user');

        if ($currentUser && $currentUser->getType() === AbstractUser::USER_ROLE_PROVIDER && $currentUser->getId()) {
            $criteria['providerId'] = (int) $currentUser->getId()->getValue();
        } else {
            $employeeIds = isset($input['employeeIds']) ? McpDataHelper::toPositiveIntList($input['employeeIds']) : array();
            if ($employeeIds !== array()) {
                $criteria['providers'] = $employeeIds;
            }
        }

        $collection = $container->get('domain.schedule.dayOff.repository')->getFiltered($criteria);
        $rawList    = $collection instanceof AbstractCollection ? $collection->toArray() : array();
        $projected  = self::projectBlockTimes($rawList);
        $offset     = ($pagination['page'] - 1) * $pagination['limit'];
        $paged      = array_slice($projected, $offset, $pagination['limit']);

        return array(
            'blockTimes'    => $paged,
            'countFiltered' => count($projected),
        );
    }

    public function checkPermission(): bool
    {
        return McpPermissions::canReadBlockTimes();
    }

    /**
     * @param mixed $blockTimes
     * @return array<int, array<string, mixed>>
     */
    public static function projectBlockTimes($blockTimes): array
    {
        return McpDataHelper::mapList($blockTimes, static function ($item) {
            $employeeName = null;
            if (isset($item['user']) && is_array($item['user'])) {
                $first        = isset($item['user']['firstName']) ? McpDataHelper::toString($item['user']['firstName']) : '';
                $last         = isset($item['user']['lastName']) ? McpDataHelper::toString($item['user']['lastName']) : '';
                $combined     = trim($first . ' ' . $last);
                $employeeName = $combined !== '' ? $combined : null;
            }

            return array(
                'id'            => isset($item['id']) ? McpDataHelper::toInt($item['id']) : 0,
                'name'          => isset($item['name']) ? McpDataHelper::toString($item['name']) : '',
                'employeeId'    => isset($item['userId']) ? McpDataHelper::toNullableId($item['userId']) : null,
                'employeeName'  => $employeeName,
                'startDateTime' => isset($item['startDate']) ? McpDataHelper::toString($item['startDate']) : '',
                'endDateTime'   => isset($item['endDate']) ? McpDataHelper::toString($item['endDate']) : '',
            );
        });
    }
}
