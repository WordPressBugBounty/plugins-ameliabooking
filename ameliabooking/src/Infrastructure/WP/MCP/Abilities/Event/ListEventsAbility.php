<?php

/**
 * @copyright © Melograno Ventures. All rights reserved.
 * @licence   See LICENCE.md for license details.
 */

declare(strict_types=1);

namespace AmeliaBooking\Infrastructure\WP\MCP\Abilities\Event;

use AmeliaBooking\Application\Controller\Booking\Event\GetEventsController;
use AmeliaBooking\Infrastructure\WP\MCP\Abilities\AbstractAmeliaAbility;
use AmeliaBooking\Infrastructure\WP\MCP\Support\McpApplicationInvoker;
use AmeliaBooking\Infrastructure\WP\MCP\Support\McpDataHelper;
use AmeliaBooking\Infrastructure\WP\MCP\Support\McpPermissions;
use WP_Error;

class ListEventsAbility extends AbstractAmeliaAbility
{
    public function getName(): string
    {
        return 'amelia/list-events';
    }

    protected function getLabel(): string
    {
        return __('List Events', 'ameliabooking');
    }

    protected function getDescription(): string
    {
        return __(
            'Use when the user asks about events, classes, workshops, or group sessions.' .
            ' Returns event IDs, periods, capacity, and availability. Call this before amelia/book-event.' .
            ' Results are paginated (use page and limit). When dates are omitted, only events from today through' .
            ' the next 90 days are returned. Date ranges longer than 180 days are automatically shortened.',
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
                'limit'  => array(
                    'type'        => 'integer',
                    'minimum'     => 1,
                    'maximum'     => 500,
                    'description' => 'Number of events per page (default 25, max 500). Use with page for pagination.',
                ),
                'search' => array(
                    'type'        => 'string',
                    'description' => 'Search events by name',
                ),
                'page'   => array(
                    'type'        => 'integer',
                    'minimum'     => 1,
                    'description' => 'Page number for pagination (default 1)',
                ),
                'dates'  => array(
                    'type'        => 'array',
                    'items'       => array('type' => 'string'),
                    'maxItems'    => 2,
                    'description' => 'Optional date range as [startDate, endDate] in YYYY-MM-DD format.' .
                        ' Defaults to today through 90 days ahead. Maximum span is 180 days.',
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
                'events'     => array(
                    'type'  => 'array',
                    'items' => array(
                        'type'       => 'object',
                        'properties' => array(
                            'id'          => array('type' => 'integer', 'description' => 'Event ID'),
                            'name'        => array('type' => 'string'),
                            'description' => array('type' => array('string', 'null')),
                            'color'       => array('type' => array('string', 'null')),
                            'price'       => array('type' => 'number'),
                            'maxCapacity' => array('type' => 'integer'),
                            'status'      => array(
                                'type'        => 'string',
                                'description' => 'Computed display status: "open", "closed", "full", "upcoming", "canceled"',
                            ),
                            'show'        => array('type' => 'boolean'),
                            'locationId'  => array('type' => array('integer', 'null')),
                            'bookedSpots' => array('type' => 'integer', 'description' => 'Number of confirmed bookings'),
                            'places'      => array(
                                'type'        => 'integer',
                                'description' => 'Remaining capacity (maxCapacity - bookedSpots)',
                            ),
                            'full'        => array('type' => 'boolean'),
                            'periods'     => array(
                                'type'  => 'array',
                                'items' => array(
                                    'type'       => 'object',
                                    'properties' => array(
                                        'periodStart' => array('type' => 'string', 'description' => 'YYYY-MM-DD HH:mm'),
                                        'periodEnd'   => array('type' => 'string', 'description' => 'YYYY-MM-DD HH:mm'),
                                    ),
                                ),
                            ),
                            'tags'        => array('type' => 'array', 'items' => array('type' => 'object')),
                        ),
                    ),
                ),
                'count'      => array(
                    'type'        => array('integer', 'null'),
                    'description' => 'Events matching filters on the current page query',
                ),
                'countTotal' => array(
                    'type'        => array('integer', 'null'),
                    'description' => 'Total events in the system',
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
        $params = array_merge(
            McpDataHelper::getListPaginationParams($input),
            array('bookings' => false)
        );

        if (!empty($input['search'])) {
            $params['search'] = sanitize_text_field((string) $input['search']);
        }

        $dates           = !empty($input['dates']) && is_array($input['dates']) ? array_values($input['dates']) : array();
        $params['dates'] = McpDataHelper::clampRange(
            isset($dates[0]) && is_string($dates[0]) ? $dates[0] : null,
            isset($dates[1]) && is_string($dates[1]) ? $dates[1] : null,
            McpDataHelper::DEFAULT_DATE_RANGE_DAYS,
            McpDataHelper::MAX_DATE_RANGE_DAYS,
            false
        );

        $data = McpApplicationInvoker::invoke(GetEventsController::class, $params, array(), 'GET');
        if ($data instanceof WP_Error) {
            return $data;
        }

        $data   = is_array($data) ? $data : array();
        $events = self::projectEvents(isset($data['events']) ? $data['events'] : array());

        return array(
            'events'     => $events,
            'count'      => array_key_exists('count', $data) && $data['count'] !== null ? (int) $data['count'] : null,
            'countTotal' => array_key_exists('countTotal', $data) && $data['countTotal'] !== null
                ? (int) $data['countTotal']
                : null,
        );
    }

    public function checkPermission(): bool
    {
        return McpPermissions::canReadEvents();
    }

    /**
     * @param mixed $events
     * @return array<int, array<string, mixed>>
     */
    public static function projectEvents($events): array
    {
        return McpDataHelper::mapList($events, function ($event) {
            return array(
                'id'          => isset($event['id']) ? McpDataHelper::toInt($event['id']) : 0,
                'name'        => isset($event['name']) ? McpDataHelper::toString($event['name']) : '',
                'description' => isset($event['description']) ? McpDataHelper::toNullableString($event['description']) : null,
                'color'       => isset($event['color']) ? McpDataHelper::toNullableString($event['color']) : null,
                'price'       => isset($event['price']) ? McpDataHelper::toFloat($event['price']) : 0.0,
                'maxCapacity' => isset($event['maxCapacity']) ? McpDataHelper::toInt($event['maxCapacity']) : 0,
                'status'      => isset($event['status']) ? McpDataHelper::toString($event['status']) : '',
                'show'        => isset($event['show']) ? McpDataHelper::toBool($event['show']) : false,
                'locationId'  => isset($event['locationId']) ? McpDataHelper::toNullableId($event['locationId']) : null,
                'bookedSpots' => isset($event['bookedSpots']) ? McpDataHelper::toInt($event['bookedSpots']) : 0,
                'places'      => isset($event['places']) ? McpDataHelper::toInt($event['places']) : 0,
                'full'        => isset($event['full']) ? McpDataHelper::toBool($event['full']) : false,
                'periods'     => McpDataHelper::mapList(
                    isset($event['periods']) ? $event['periods'] : array(),
                    function ($period) {
                        return array(
                            'periodStart' => isset($period['periodStart']) ? (string) $period['periodStart'] : '',
                            'periodEnd'   => isset($period['periodEnd']) ? (string) $period['periodEnd'] : '',
                        );
                    }
                ),
                'tags'        => McpDataHelper::mapList(
                    isset($event['tags']) ? $event['tags'] : array(),
                    function ($tag) {
                        return array(
                            'id'   => isset($tag['id']) ? (int) $tag['id'] : 0,
                            'name' => isset($tag['name']) ? (string) $tag['name'] : '',
                        );
                    }
                ),
            );
        });
    }
}
