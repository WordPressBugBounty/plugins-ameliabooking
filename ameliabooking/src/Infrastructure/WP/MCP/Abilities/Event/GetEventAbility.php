<?php

/**
 * @copyright © Melograno Ventures. All rights reserved.
 * @licence   See LICENCE.md for license details.
 */

declare(strict_types=1);

namespace AmeliaBooking\Infrastructure\WP\MCP\Abilities\Event;

use AmeliaBooking\Application\Controller\Booking\Event\GetEventController;
use AmeliaBooking\Domain\Common\Exceptions\InvalidArgumentException;
use AmeliaBooking\Domain\Entity\Booking\Event\Event;
use AmeliaBooking\Infrastructure\Common\Exceptions\NotFoundException;
use AmeliaBooking\Infrastructure\WP\MCP\Abilities\AbstractAmeliaAbility;
use AmeliaBooking\Infrastructure\WP\MCP\Support\McpApplicationInvoker;
use AmeliaBooking\Infrastructure\WP\MCP\Support\McpDataHelper;
use AmeliaBooking\Infrastructure\WP\MCP\Support\McpPermissions;
use WP_Error;

class GetEventAbility extends AbstractAmeliaAbility
{
    public function getName(): string
    {
        return 'amelia/get-event';
    }

    protected function getLabel(): string
    {
        return __('Get Event', 'ameliabooking');
    }

    protected function getDescription(): string
    {
        return __(
            'Use when the user asks for full details of a specific group event, workshop, or class' .
            ' (periods, capacity, open places, revenue summary, organizer, location, custom ticket tiers, and attendees).' .
            ' Use amelia/list-events first to find eventId.',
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
            'properties'           => array(
                'eventId' => array(
                    'type'        => 'integer',
                    'minimum'     => 1,
                    'description' => 'Event ID (required). Use amelia/list-events to find IDs.',
                ),
            ),
            'required'             => array('eventId'),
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
                'event' => array(
                    'type'       => 'object',
                    'properties' => array(
                        'id'            => array('type' => 'integer'),
                        'name'          => array('type' => 'string'),
                        'description'   => array('type' => array('string', 'null')),
                        'status'        => array('type' => 'string'),
                        'price'         => array('type' => 'number'),
                        'totalPrice'    => array('type' => 'number'),
                        'paidPrice'     => array('type' => 'number'),
                        'maxCapacity'   => array('type' => 'integer'),
                        'bookedSpots'   => array('type' => 'integer'),
                        'places'        => array('type' => 'integer'),
                        'waitingSpots'  => array('type' => 'integer'),
                        'bookable'      => array('type' => 'boolean'),
                        'cancelable'    => array('type' => 'boolean'),
                        'opened'        => array('type' => 'boolean'),
                        'closed'        => array('type' => 'boolean'),
                        'full'          => array('type' => 'boolean'),
                        'show'          => array('type' => 'boolean'),
                        'color'         => array('type' => array('string', 'null')),
                        'startDate'     => array('type' => 'string'),
                        'startTime'     => array('type' => 'string'),
                        'endDate'       => array('type' => 'string'),
                        'location'      => array(
                            'type'       => array('object', 'null'),
                            'properties' => array(
                                'id'      => array('type' => array('integer', 'null')),
                                'name'    => array('type' => array('string', 'null')),
                                'address' => array('type' => array('string', 'null')),
                            ),
                        ),
                        'organizer'     => array(
                            'type'       => array('object', 'null'),
                            'properties' => array(
                                'id'        => array('type' => 'integer'),
                                'firstName' => array('type' => 'string'),
                                'lastName'  => array('type' => array('string', 'null')),
                            ),
                        ),
                        'periods'       => array(
                            'type'  => 'array',
                            'items' => array(
                                'type'       => 'object',
                                'properties' => array(
                                    'id'                => array('type' => 'integer'),
                                    'periodStart'       => array('type' => 'string'),
                                    'periodEnd'         => array('type' => 'string'),
                                    'googleMeetUrl'     => array('type' => array('string', 'null')),
                                    'microsoftTeamsUrl' => array('type' => array('string', 'null')),
                                    'lessonSpace'       => array('type' => array('string', 'null')),
                                ),
                            ),
                        ),
                        'customTickets' => array(
                            'type'  => 'array',
                            'items' => array(
                                'type'       => 'object',
                                'properties' => array(
                                    'id'      => array('type' => 'integer'),
                                    'name'    => array('type' => 'string'),
                                    'enabled' => array('type' => 'boolean'),
                                    'price'   => array('type' => 'number'),
                                    'spots'   => array('type' => 'integer'),
                                    'sold'    => array('type' => 'integer'),
                                ),
                            ),
                        ),
                        'bookingsCount' => array('type' => 'integer'),
                        'bookings'      => array(
                            'type'  => 'array',
                            'items' => array(
                                'type'       => 'object',
                                'properties' => array(
                                    'id'       => array('type' => 'integer'),
                                    'status'   => array('type' => 'string'),
                                    'persons'  => array('type' => 'integer'),
                                    'customer' => array(
                                        'type'       => array('object', 'null'),
                                        'properties' => array(
                                            'id'        => array('type' => 'integer'),
                                            'firstName' => array('type' => 'string'),
                                            'lastName'  => array('type' => 'string'),
                                            'email'     => array('type' => array('string', 'null')),
                                            'phone'     => array('type' => array('string', 'null')),
                                        ),
                                    ),
                                    'payment'  => array(
                                        'type'       => array('object', 'null'),
                                        'properties' => array(
                                            'status' => array('type' => 'string'),
                                            'amount' => array('type' => 'number'),
                                            'paid'   => array('type' => 'number'),
                                            'due'    => array('type' => 'number'),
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
        $eventId = isset($input['eventId']) ? McpDataHelper::toInt($input['eventId']) : 0;
        if ($eventId <= 0) {
            return new WP_Error(
                'amelia_invalid_request',
                __('Valid eventId (>0) is required.', 'ameliabooking'),
                array('status' => 400)
            );
        }

        $description = null;
        try {
            $existing = McpApplicationInvoker::getContainer()
                ->get('domain.booking.event.repository')
                ->getById($eventId);
            if (!$existing instanceof Event) {
                throw new NotFoundException('Event not found');
            }
            $existingArr = $existing->toArray();
            $description = isset($existingArr['description'])
                ? McpDataHelper::toNullableString($existingArr['description'])
                : null;
        } catch (InvalidArgumentException | NotFoundException $e) {
            return new WP_Error(
                'amelia_not_found',
                sprintf(
                    /* translators: %d: event ID */
                    __('Event ID %d not found. Use amelia/list-events to find valid IDs.', 'ameliabooking'),
                    $eventId
                ),
                array('status' => 404)
            );
        }

        $data = McpApplicationInvoker::invoke(
            GetEventController::class,
            array('drawer' => 1),
            array('id' => $eventId),
            'GET'
        );

        if ($data instanceof WP_Error) {
            return $data;
        }

        $data  = is_array($data) ? $data : array();
        $event = isset($data['event']) && is_array($data['event']) ? $data['event'] : array();
        if (!isset($event['description']) && $description !== null) {
            $event['description'] = $description;
        }

        return array(
            'event' => self::projectEventDetails($event),
        );
    }

    public function checkPermission(): bool
    {
        return McpPermissions::canReadEvents();
    }

    /**
     * @param array<string, mixed> $event
     * @return array<string, mixed>
     */
    public static function projectEventDetails(array $event): array
    {
        $location = null;
        if (isset($event['location']) && is_array($event['location'])) {
            $rawLoc   = $event['location'];
            $location = array(
                'id'      => isset($rawLoc['id']) ? McpDataHelper::toNullableId($rawLoc['id']) : null,
                'name'    => isset($rawLoc['name']) ? McpDataHelper::toNullableString($rawLoc['name']) : null,
                'address' => isset($rawLoc['address']) ? McpDataHelper::toNullableString($rawLoc['address']) : null,
            );
        }

        $organizer = null;
        if (isset($event['organizer']) && is_array($event['organizer'])) {
            $rawOrg    = $event['organizer'];
            $organizer = array(
                'id'        => isset($rawOrg['id']) ? McpDataHelper::toInt($rawOrg['id']) : 0,
                'firstName' => isset($rawOrg['firstName']) ? McpDataHelper::toString($rawOrg['firstName']) : '',
                'lastName'  => isset($rawOrg['lastName']) ? McpDataHelper::toNullableString($rawOrg['lastName']) : null,
            );
        }

        $bookings = McpDataHelper::mapList(
            isset($event['bookings']) ? $event['bookings'] : array(),
            static function ($booking) {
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
                    $payment = array(
                        'status' => isset($rawPay['status']) ? McpDataHelper::toString($rawPay['status']) : '',
                        'amount' => isset($rawPay['amount'])
                            ? McpDataHelper::toFloat($rawPay['amount'])
                            : (isset($rawPay['total']) ? McpDataHelper::toFloat($rawPay['total']) : 0.0),
                        'paid'   => isset($rawPay['paid']) ? McpDataHelper::toFloat($rawPay['paid']) : 0.0,
                        'due'    => isset($rawPay['due']) ? McpDataHelper::toFloat($rawPay['due']) : 0.0,
                    );
                }

                return array(
                    'id'       => isset($booking['id']) ? McpDataHelper::toInt($booking['id']) : 0,
                    'status'   => isset($booking['status']) ? McpDataHelper::toString($booking['status']) : '',
                    'persons'  => isset($booking['persons'])
                        ? McpDataHelper::toInt($booking['persons'], 1)
                        : (isset($booking['bookedSpots']) ? McpDataHelper::toInt($booking['bookedSpots'], 1) : 1),
                    'customer' => $customer,
                    'payment'  => $payment,
                );
            }
        );

        return array(
            'id'            => isset($event['id']) ? McpDataHelper::toInt($event['id']) : 0,
            'name'          => isset($event['name']) ? McpDataHelper::toString($event['name']) : '',
            'description'   => isset($event['description']) ? McpDataHelper::toNullableString($event['description']) : null,
            'status'        => isset($event['status']) ? McpDataHelper::toString($event['status']) : '',
            'price'         => isset($event['price']) ? McpDataHelper::toFloat($event['price']) : 0.0,
            'totalPrice'    => isset($event['totalPrice']) ? McpDataHelper::toFloat($event['totalPrice']) : 0.0,
            'paidPrice'     => isset($event['paidPrice']) ? McpDataHelper::toFloat($event['paidPrice']) : 0.0,
            'maxCapacity'   => isset($event['maxCapacity']) ? McpDataHelper::toInt($event['maxCapacity']) : 0,
            'bookedSpots'   => isset($event['bookedSpots']) ? McpDataHelper::toInt($event['bookedSpots']) : 0,
            'places'        => isset($event['places']) ? McpDataHelper::toInt($event['places']) : 0,
            'waitingSpots'  => isset($event['waiting']) ? McpDataHelper::toInt($event['waiting']) : 0,
            'bookable'      => isset($event['bookable']) ? McpDataHelper::toBool($event['bookable']) : false,
            'cancelable'    => isset($event['cancelable']) ? McpDataHelper::toBool($event['cancelable']) : false,
            'opened'        => isset($event['opened']) ? McpDataHelper::toBool($event['opened']) : false,
            'closed'        => isset($event['closed']) ? McpDataHelper::toBool($event['closed']) : false,
            'full'          => isset($event['full']) ? McpDataHelper::toBool($event['full']) : false,
            'show'          => isset($event['show']) ? McpDataHelper::toBool($event['show'], true) : true,
            'color'         => isset($event['color']) ? McpDataHelper::toNullableString($event['color']) : null,
            'startDate'     => isset($event['startDate']) ? McpDataHelper::toString($event['startDate']) : '',
            'startTime'     => isset($event['startTime']) ? McpDataHelper::toString($event['startTime']) : '',
            'endDate'       => isset($event['endDate']) ? McpDataHelper::toString($event['endDate']) : '',
            'location'      => $location,
            'organizer'     => $organizer,
            'periods'       => McpDataHelper::mapList(
                isset($event['periods']) ? array_values((array) $event['periods']) : array(),
                static function ($period) {
                    return array(
                        'id'                => isset($period['id']) ? McpDataHelper::toInt($period['id']) : 0,
                        'periodStart'       => isset($period['periodStart']) ? McpDataHelper::toString($period['periodStart']) : '',
                        'periodEnd'         => isset($period['periodEnd']) ? McpDataHelper::toString($period['periodEnd']) : '',
                        'googleMeetUrl'     => isset($period['googleMeetUrl']) ? McpDataHelper::toNullableString($period['googleMeetUrl']) : null,
                        'microsoftTeamsUrl' => isset($period['microsoftTeamsUrl'])
                            ? McpDataHelper::toNullableString($period['microsoftTeamsUrl'])
                            : null,
                        'lessonSpace'       => isset($period['lessonSpace']) ? McpDataHelper::toNullableString($period['lessonSpace']) : null,
                    );
                }
            ),
            'customTickets' => McpDataHelper::mapList(
                isset($event['customTickets']) && is_array($event['customTickets']) ? array_values($event['customTickets']) : array(),
                static function ($ticket) {
                    return array(
                        'id'      => isset($ticket['id']) ? McpDataHelper::toInt($ticket['id']) : 0,
                        'name'    => isset($ticket['name']) ? McpDataHelper::toString($ticket['name']) : '',
                        'enabled' => isset($ticket['enabled']) ? McpDataHelper::toBool($ticket['enabled'], true) : true,
                        'price'   => isset($ticket['price']) ? McpDataHelper::toFloat($ticket['price']) : 0.0,
                        'spots'   => isset($ticket['spots']) ? McpDataHelper::toInt($ticket['spots']) : 0,
                        'sold'    => isset($ticket['sold']) ? McpDataHelper::toInt($ticket['sold']) : 0,
                    );
                }
            ),
            'bookingsCount' => count($bookings),
            'bookings'      => $bookings,
        );
    }
}
