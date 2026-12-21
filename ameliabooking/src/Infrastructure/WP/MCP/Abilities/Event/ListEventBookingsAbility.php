<?php

/**
 * @copyright © Melograno Ventures. All rights reserved.
 * @licence   See LICENCE.md for license details.
 */

declare(strict_types=1);

namespace AmeliaBooking\Infrastructure\WP\MCP\Abilities\Event;

use AmeliaBooking\Application\Controller\Booking\Event\GetEventBookingsController;
use AmeliaBooking\Infrastructure\WP\MCP\Abilities\AbstractAmeliaAbility;
use AmeliaBooking\Infrastructure\WP\MCP\Support\McpApplicationInvoker;
use AmeliaBooking\Infrastructure\WP\MCP\Support\McpDataHelper;
use AmeliaBooking\Infrastructure\WP\MCP\Support\McpPermissions;
use WP_Error;

class ListEventBookingsAbility extends AbstractAmeliaAbility
{
    private const ALLOWED_STATUSES = array('approved', 'pending', 'canceled', 'rejected', 'waiting');

    public function getName(): string
    {
        return 'amelia/list-event-bookings';
    }

    protected function getLabel(): string
    {
        return __('List Event Bookings', 'ameliabooking');
    }

    protected function getDescription(): string
    {
        return __(
            'Use when the user asks for registered attendees/bookings across one or more events,' .
            ' filtered by eventId, customerId, booking status, search term, or date range.' .
            ' Returns paginated event bookings with customer info, spots booked, check-in code, and payment summary.',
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
                'eventId'    => array(
                    'type'        => 'integer',
                    'minimum'     => 1,
                    'description' => 'Filter bookings for a specific event ID (optional). Use amelia/list-events to find IDs.',
                ),
                'customerId' => array(
                    'type'        => 'integer',
                    'minimum'     => 1,
                    'description' => 'Filter bookings by customer ID (optional).',
                ),
                'status'     => array(
                    'type'        => 'string',
                    'enum'        => self::ALLOWED_STATUSES,
                    'description' => 'Filter by booking status: "approved", "pending", "canceled", "rejected", or "waiting".',
                ),
                'search'     => array(
                    'type'        => 'string',
                    'description' => 'Search attendee name, email, or booking code.',
                ),
                'dates'      => array(
                    'type'        => 'array',
                    'items'       => array('type' => 'string'),
                    'maxItems'    => 2,
                    'description' => 'Optional date range [startDate, endDate] in YYYY-MM-DD format.' .
                        ' When eventId is omitted, defaults to today through 90 days ahead (max 180-day span).',
                ),
                'limit'      => array(
                    'type'        => 'integer',
                    'minimum'     => 1,
                    'maximum'     => 500,
                    'description' => 'Items per page (default 25, max 500).',
                ),
                'page'       => array(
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
                'bookings'      => array(
                    'type'  => 'array',
                    'items' => array(
                        'type'       => 'object',
                        'properties' => array(
                            'id'         => array('type' => 'integer', 'description' => 'CustomerBooking ID'),
                            'status'     => array('type' => 'string'),
                            'persons'    => array('type' => 'integer'),
                            'code'       => array('type' => 'string'),
                            'cancelable' => array('type' => 'boolean'),
                            'created'    => array('type' => array('string', 'null')),
                            'event'      => array(
                                'type'       => array('object', 'null'),
                                'properties' => array(
                                    'id'        => array('type' => 'integer'),
                                    'name'      => array('type' => 'string'),
                                    'startDate' => array('type' => 'string'),
                                    'endDate'   => array('type' => 'string'),
                                    'startTime' => array('type' => 'string'),
                                ),
                            ),
                            'customer'   => array(
                                'type'       => array('object', 'null'),
                                'properties' => array(
                                    'id'        => array('type' => 'integer'),
                                    'firstName' => array('type' => 'string'),
                                    'lastName'  => array('type' => 'string'),
                                    'email'     => array('type' => array('string', 'null')),
                                    'phone'     => array('type' => array('string', 'null')),
                                ),
                            ),
                            'payment'    => array(
                                'type'       => array('object', 'null'),
                                'properties' => array(
                                    'status' => array('type' => 'string'),
                                    'total'  => array('type' => 'number'),
                                    'paid'   => array('type' => 'number'),
                                    'due'    => array('type' => 'number'),
                                ),
                            ),
                        ),
                    ),
                ),
                'filteredCount' => array('type' => 'integer'),
                'totalCount'    => array('type' => 'integer'),
            ),
        );
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>|WP_Error
     */
    public function execute(array $input)
    {
        $params = McpDataHelper::getListPaginationParams($input);

        $eventId = isset($input['eventId']) ? McpDataHelper::toNullableId($input['eventId']) : null;
        if ($eventId !== null) {
            $params['events'] = array($eventId);
        }

        $customerId = isset($input['customerId']) ? McpDataHelper::toNullableId($input['customerId']) : null;
        if ($customerId !== null) {
            $params['customers'] = array($customerId);
        }

        if (isset($input['status'])) {
            $status = sanitize_text_field(McpDataHelper::toString($input['status']));
            if ($status !== '') {
                if (!in_array($status, self::ALLOWED_STATUSES, true)) {
                    return new WP_Error(
                        'amelia_invalid_request',
                        __('Invalid status filter for event bookings.', 'ameliabooking'),
                        array('status' => 400)
                    );
                }
                $params['status'] = $status;
            }
        }

        if (isset($input['search'])) {
            $search = sanitize_text_field(McpDataHelper::toString($input['search']));
            if ($search !== '') {
                $params['search'] = $search;
            }
        }

        $hasDates = !empty($input['dates']) && is_array($input['dates']);
        if ($hasDates || $eventId === null) {
            $dates           = $hasDates ? array_values($input['dates']) : array();
            $params['dates'] = McpDataHelper::clampRange(
                isset($dates[0]) && is_string($dates[0]) ? $dates[0] : null,
                isset($dates[1]) && is_string($dates[1]) ? $dates[1] : null,
                McpDataHelper::DEFAULT_DATE_RANGE_DAYS,
                McpDataHelper::MAX_DATE_RANGE_DAYS,
                false
            );
        }

        $data = McpApplicationInvoker::invoke(GetEventBookingsController::class, $params, array(), 'GET');
        if ($data instanceof WP_Error) {
            return $data;
        }

        $data     = is_array($data) ? $data : array();
        $bookings = self::projectEventBookings(isset($data['bookings']) ? $data['bookings'] : array());

        return array(
            'bookings'      => $bookings,
            'filteredCount' => isset($data['filteredCount']) ? McpDataHelper::toInt($data['filteredCount']) : count($bookings),
            'totalCount'    => isset($data['totalCount']) ? McpDataHelper::toInt($data['totalCount']) : count($bookings),
        );
    }

    public function checkPermission(): bool
    {
        return McpPermissions::canReadEvents();
    }

    /**
     * @param mixed $bookings
     * @return array<int, array<string, mixed>>
     */
    public static function projectEventBookings($bookings): array
    {
        return McpDataHelper::mapList($bookings, static function ($booking) {
            $event = null;
            if (isset($booking['event']) && is_array($booking['event'])) {
                $rawEv = $booking['event'];
                $event = array(
                    'id'        => isset($rawEv['id']) ? McpDataHelper::toInt($rawEv['id']) : 0,
                    'name'      => isset($rawEv['name']) ? McpDataHelper::toString($rawEv['name']) : '',
                    'startDate' => isset($rawEv['startDate']) ? McpDataHelper::toString($rawEv['startDate']) : '',
                    'endDate'   => isset($rawEv['endDate']) ? McpDataHelper::toString($rawEv['endDate']) : '',
                    'startTime' => isset($rawEv['startTime']) ? McpDataHelper::toString($rawEv['startTime']) : '',
                );
            }

            $customer = null;
            if (isset($booking['customer']) && is_array($booking['customer'])) {
                $rawCust  = $booking['customer'];
                $customer = array(
                    'id'        => isset($rawCust['id']) ? McpDataHelper::toInt($rawCust['id']) : 0,
                    'firstName' => isset($rawCust['firstName']) ? McpDataHelper::toString($rawCust['firstName']) : '',
                    'lastName'  => isset($rawCust['lastName']) ? McpDataHelper::toString($rawCust['lastName']) : '',
                    'email'     => isset($rawCust['email']) ? McpDataHelper::toNullableString($rawCust['email']) : null,
                    'phone'     => isset($rawCust['phone']) ? McpDataHelper::toNullableString($rawCust['phone']) : null,
                );
            }

            $payment = null;
            if (isset($booking['payment']) && is_array($booking['payment'])) {
                $rawPay  = $booking['payment'];
                $total   = isset($rawPay['total']) ? McpDataHelper::toFloat($rawPay['total']) : 0.0;
                $paid    = isset($rawPay['paid']) ? McpDataHelper::toFloat($rawPay['paid']) : 0.0;
                $payment = array(
                    'status' => isset($rawPay['status']) ? McpDataHelper::toString($rawPay['status']) : '',
                    'total'  => $total,
                    'paid'   => $paid,
                    'due'    => isset($rawPay['due']) ? McpDataHelper::toFloat($rawPay['due']) : max(0.0, $total - $paid),
                );
            }

            return array(
                'id'         => isset($booking['id']) ? McpDataHelper::toInt($booking['id']) : 0,
                'status'     => isset($booking['status']) ? McpDataHelper::toString($booking['status']) : '',
                'persons'    => isset($booking['persons']) ? McpDataHelper::toInt($booking['persons'], 1) : 1,
                'code'       => isset($booking['code']) ? McpDataHelper::toString($booking['code']) : '',
                'cancelable' => isset($booking['cancelable']) ? McpDataHelper::toBool($booking['cancelable']) : false,
                'created'    => isset($booking['created']) ? McpDataHelper::toNullableString($booking['created']) : null,
                'event'      => $event,
                'customer'   => $customer,
                'payment'    => $payment,
            );
        });
    }
}
