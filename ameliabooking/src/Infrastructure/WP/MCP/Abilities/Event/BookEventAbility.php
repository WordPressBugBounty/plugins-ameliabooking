<?php

/**
 * @copyright © Melograno Ventures. All rights reserved.
 * @licence   See LICENCE.md for license details.
 */

declare(strict_types=1);

namespace AmeliaBooking\Infrastructure\WP\MCP\Abilities\Event;

use AmeliaBooking\Application\Controller\Booking\Appointment\AddBookingController;
use AmeliaBooking\Infrastructure\WP\MCP\Abilities\AbstractAmeliaAbility;
use AmeliaBooking\Infrastructure\WP\MCP\Support\McpApplicationInvoker;
use AmeliaBooking\Infrastructure\WP\MCP\Support\McpDataHelper;
use AmeliaBooking\Infrastructure\WP\MCP\Support\McpPermissions;
use Throwable;
use WP_Error;

class BookEventAbility extends AbstractAmeliaAbility
{
    public function getName(): string
    {
        return 'amelia/book-event';
    }

    protected function getLabel(): string
    {
        return __('Book Event', 'ameliabooking');
    }

    protected function getDescription(): string
    {
        return __(
            'Use when the user wants to register or enroll a customer in an event, class, or group session.' .
            ' ALWAYS confirm the event and customer with the user before calling.' .
            ' Use amelia/list-events for eventId and amelia/list-customers or amelia/add-customer for customerId.',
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
                'eventId'    => array(
                    'type'        => 'integer',
                    'description' => 'Event ID. Use amelia/list-events to find IDs. Confirm with the user before submitting.',
                ),
                'customerId' => array(
                    'type'        => 'integer',
                    'description' => 'Customer ID. Use amelia/list-customers to find IDs. Confirm with the user before submitting.',
                ),
                'persons'    => array(
                    'type'        => 'integer',
                    'minimum'     => 1,
                    'description' => 'Number of persons attending. Default: 1',
                ),
            ),
            'required'             => array('eventId', 'customerId'),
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
                'type'               => array('type' => 'string', 'description' => 'Always "event" for this ability'),
                'event'              => array(
                    'type'        => array('object', 'null'),
                    'description' => 'The event that was booked',
                    'properties'  => array(
                        'id'          => array('type' => 'integer'),
                        'name'        => array('type' => 'string'),
                        'maxCapacity' => array('type' => 'integer'),
                        'bookedSpots' => array('type' => 'integer'),
                    ),
                ),
                'booking'            => array(
                    'type'        => array('object', 'null'),
                    'description' => 'The CustomerBooking record created for this customer',
                    'properties'  => array(
                        'id'         => array('type' => 'integer', 'description' => 'CustomerBooking ID'),
                        'customerId' => array('type' => 'integer'),
                        'persons'    => array('type' => 'integer'),
                        'status'     => array('type' => 'string'),
                        'price'      => array('type' => 'number'),
                    ),
                ),
                'customer'           => array(
                    'type'       => array('object', 'null'),
                    'properties' => array(
                        'id'        => array('type' => 'integer'),
                        'firstName' => array('type' => 'string'),
                        'lastName'  => array('type' => 'string'),
                        'email'     => array('type' => array('string', 'null')),
                    ),
                ),
                'paymentId'          => array('type' => array('integer', 'null')),
                'customerCabinetUrl' => array('type' => array('string', 'null'), 'description' => 'Customer self-service URL'),
            ),
        );
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>|WP_Error
     */
    public function execute(array $input)
    {
        $eventId    = isset($input['eventId']) ? McpDataHelper::toInt($input['eventId']) : 0;
        $customerId = isset($input['customerId']) ? McpDataHelper::toInt($input['customerId']) : 0;
        $persons    = isset($input['persons']) ? max(1, McpDataHelper::toInt($input['persons'], 1)) : 1;

        if ($eventId <= 0 || $customerId <= 0) {
            return new WP_Error(
                'amelia_invalid_request',
                __('Valid eventId (>0) and customerId (>0) are required.', 'ameliabooking'),
                array('status' => 400)
            );
        }

        // Amelia only enforces event capacity for customer bookings; a backend booking may overbook.
        // The AI client books on behalf of the business, so keep it within the event's capacity.
        $before = (new GetEventAbility())->execute(array('eventId' => $eventId));
        if ($before instanceof WP_Error) {
            return $before;
        }

        $places = isset($before['event']['places']) ? (int) $before['event']['places'] : 0;
        if ($places < $persons) {
            return new WP_Error(
                'amelia_event_full',
                $places > 0
                    ? sprintf(
                        /* translators: %d: number of free spots */
                        __('Not enough free spots on this event. Only %d spot(s) left.', 'ameliabooking'),
                        $places
                    )
                    : __('This event is full. No free spots are left.', 'ameliabooking'),
                array('status' => 409)
            );
        }

        $data = McpApplicationInvoker::invoke(
            AddBookingController::class,
            array(
                'type'                         => 'event',
                'eventId'                      => $eventId,
                'notifyParticipants'           => 1,
                'runInstantPostBookingActions' => true,
                'isBackendOrCabinet'           => true,
                'payment'                      => array('gateway' => 'onSite'),
                'bookings'                     => array(
                    array(
                        'eventId'    => $eventId,
                        'customerId' => $customerId,
                        'persons'    => $persons,
                        'status'     => 'approved',
                        'customer'   => array('id' => $customerId),
                    ),
                ),
            )
        );

        if ($data instanceof WP_Error) {
            return $data;
        }

        $result = self::projectBookEventResult(is_array($data) ? $data : array());

        // The booking response echoes the request (customer ID only, no fresh spot count): report saved data.
        $after = (new GetEventAbility())->execute(array('eventId' => $eventId));
        if (is_array($after) && isset($after['event']) && is_array($after['event'])) {
            $result['event'] = array(
                'id'          => (int) $after['event']['id'],
                'name'        => (string) $after['event']['name'],
                'maxCapacity' => (int) $after['event']['maxCapacity'],
                'bookedSpots' => (int) $after['event']['bookedSpots'],
            );
        }

        $customer = self::loadCustomer($customerId);
        if ($customer !== null) {
            $result['customer'] = $customer;
        }

        return $result;
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function loadCustomer(int $customerId): ?array
    {
        try {
            $customer = McpApplicationInvoker::getContainer()
                ->get('domain.users.customers.repository')
                ->getById($customerId);
        } catch (Throwable $e) {
            return null;
        }

        if (!is_object($customer) || !method_exists($customer, 'toArray')) {
            return null;
        }

        $raw = $customer->toArray();

        return array(
            'id'        => $customerId,
            'firstName' => isset($raw['firstName']) ? McpDataHelper::toString($raw['firstName']) : '',
            'lastName'  => isset($raw['lastName']) ? McpDataHelper::toString($raw['lastName']) : '',
            'email'     => isset($raw['email']) ? McpDataHelper::toNullableString($raw['email']) : null,
        );
    }

    public function checkPermission(): bool
    {
        return McpPermissions::canWriteEvents();
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public static function projectBookEventResult(array $data): array
    {
        $event = null;
        if (isset($data['event']) && is_array($data['event'])) {
            $raw   = $data['event'];
            $event = array(
                'id'          => isset($raw['id']) ? McpDataHelper::toInt($raw['id']) : 0,
                'name'        => isset($raw['name']) ? McpDataHelper::toString($raw['name']) : '',
                'maxCapacity' => isset($raw['maxCapacity']) ? McpDataHelper::toInt($raw['maxCapacity']) : 0,
                'bookedSpots' => isset($raw['bookedSpots']) ? McpDataHelper::toInt($raw['bookedSpots']) : 0,
            );
        }

        $booking = null;
        if (isset($data['booking']) && is_array($data['booking'])) {
            $raw     = $data['booking'];
            $booking = array(
                'id'         => isset($raw['id']) ? McpDataHelper::toInt($raw['id']) : 0,
                'customerId' => isset($raw['customerId']) ? McpDataHelper::toInt($raw['customerId']) : 0,
                'persons'    => isset($raw['persons']) ? McpDataHelper::toInt($raw['persons'], 1) : 1,
                'status'     => isset($raw['status']) ? McpDataHelper::toString($raw['status']) : '',
                'price'      => isset($raw['price']) ? McpDataHelper::toFloat($raw['price']) : 0.0,
            );
        }

        $customer = null;
        if (isset($data['customer']) && is_array($data['customer'])) {
            $raw      = $data['customer'];
            $customer = array(
                'id'        => isset($raw['id']) ? McpDataHelper::toInt($raw['id']) : 0,
                'firstName' => isset($raw['firstName']) ? McpDataHelper::toString($raw['firstName']) : '',
                'lastName'  => isset($raw['lastName']) ? McpDataHelper::toString($raw['lastName']) : '',
                'email'     => isset($raw['email']) ? McpDataHelper::toNullableString($raw['email']) : null,
            );
        }

        return array(
            'type'               => 'event',
            'event'              => $event,
            'booking'            => $booking,
            'customer'           => $customer,
            'paymentId'          => isset($data['paymentId']) ? McpDataHelper::toNullableId($data['paymentId']) : null,
            'customerCabinetUrl' => isset($data['customerCabinetUrl'])
                ? McpDataHelper::toNullableString($data['customerCabinetUrl'])
                : null,
        );
    }
}
