<?php

/**
 * @copyright © Melograno Ventures. All rights reserved.
 * @licence   See LICENCE.md for license details.
 */

declare(strict_types=1);

namespace AmeliaBooking\Infrastructure\WP\MCP\Abilities\Appointment;

use AmeliaBooking\Application\Controller\Booking\Appointment\GetAppointmentController;
use AmeliaBooking\Infrastructure\Common\Exceptions\NotFoundException;
use AmeliaBooking\Infrastructure\WP\MCP\Abilities\AbstractAmeliaAbility;
use AmeliaBooking\Infrastructure\WP\MCP\Resources\AppointmentCardAppResource;
use AmeliaBooking\Infrastructure\WP\MCP\Support\McpApplicationInvoker;
use AmeliaBooking\Infrastructure\WP\MCP\Support\McpDataHelper;
use AmeliaBooking\Infrastructure\WP\MCP\Support\McpPermissions;
use WP_Error;

class GetAppointmentAbility extends AbstractAmeliaAbility
{
    public function getName(): string
    {
        return 'amelia/get-appointment';
    }

    protected function getLabel(): string
    {
        return __('Get Appointment', 'ameliabooking');
    }

    protected function getDescription(): string
    {
        return __(
            'Use when the user asks for full details of a specific appointment (customer info, payment summary,' .
            ' extras, custom fields, meeting links, notes, or reschedule/cancel eligibility).' .
            ' Use amelia/list-appointments first to find the appointmentId.',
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
    protected function getMcpMeta(): array
    {
        return AppointmentCardAppResource::toolMeta();
    }

    /**
     * @return array<string, mixed>
     */
    protected function getInputSchema(): array
    {
        return array(
            'type'                 => 'object',
            'properties'           => array(
                'appointmentId' => array(
                    'type'        => 'integer',
                    'minimum'     => 1,
                    'description' => 'Appointment ID (required). Use amelia/list-appointments to find IDs.',
                ),
                'language'      => AppointmentCardAppResource::languageSchemaProperty(),
            ),
            'required'             => array('appointmentId'),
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
                'appointment' => array(
                    'type'       => 'object',
                    'properties' => array(
                        'id'                 => array('type' => 'integer'),
                        'status'             => array('type' => 'string'),
                        'bookingStart'       => array('type' => 'string', 'description' => 'YYYY-MM-DD HH:mm:ss'),
                        'bookingEnd'         => array('type' => 'string', 'description' => 'YYYY-MM-DD HH:mm:ss'),
                        'note'               => array('type' => array('string', 'null')),
                        'bookedSpots'        => array('type' => 'integer'),
                        'totalPrice'         => array('type' => 'number'),
                        'paidPrice'          => array('type' => 'number'),
                        'cancelable'         => array('type' => 'boolean'),
                        'reschedulable'      => array('type' => 'boolean'),
                        'recurringCount'     => array('type' => 'integer'),
                        'googleMeetLink'     => array('type' => array('string', 'null')),
                        'zoomJoinLink'       => array('type' => array('string', 'null')),
                        'microsoftTeamsLink' => array('type' => array('string', 'null')),
                        'lessonSpace'        => array('type' => array('string', 'null')),
                        'service'            => array(
                            'type'       => array('object', 'null'),
                            'properties' => array(
                                'id'   => array('type' => 'integer'),
                                'name' => array('type' => 'string'),
                            ),
                        ),
                        'employee'           => array(
                            'type'       => array('object', 'null'),
                            'properties' => array(
                                'id'        => array('type' => 'integer'),
                                'firstName' => array('type' => 'string'),
                                'lastName'  => array('type' => array('string', 'null')),
                            ),
                        ),
                        'location'           => array(
                            'type'       => array('object', 'null'),
                            'properties' => array(
                                'id'   => array('type' => 'integer'),
                                'name' => array('type' => array('string', 'null')),
                            ),
                        ),
                        'bookings'           => array(
                            'type'  => 'array',
                            'items' => array(
                                'type'       => 'object',
                                'properties' => array(
                                    'id'           => array('type' => 'integer', 'description' => 'CustomerBooking ID'),
                                    'status'       => array('type' => 'string'),
                                    'persons'      => array('type' => 'integer'),
                                    'duration'     => array('type' => 'integer'),
                                    'customer'     => array(
                                        'type'       => array('object', 'null'),
                                        'properties' => array(
                                            'id'        => array('type' => 'integer'),
                                            'firstName' => array('type' => 'string'),
                                            'lastName'  => array('type' => 'string'),
                                            'email'     => array('type' => array('string', 'null')),
                                            'phone'     => array('type' => array('string', 'null')),
                                        ),
                                    ),
                                    'payment'      => array(
                                        'type'       => array('object', 'null'),
                                        'properties' => array(
                                            'id'         => array('type' => array('integer', 'null')),
                                            'status'     => array('type' => 'string'),
                                            'total'      => array('type' => 'number'),
                                            'paid'       => array('type' => 'number'),
                                            'due'        => array('type' => 'number'),
                                            'discount'   => array('type' => 'number'),
                                            'couponCode' => array('type' => array('string', 'null')),
                                        ),
                                    ),
                                    'extras'       => array(
                                        'type'  => 'array',
                                        'items' => array(
                                            'type'       => 'object',
                                            'properties' => array(
                                                'extraId'  => array('type' => 'integer'),
                                                'name'     => array('type' => array('string', 'null')),
                                                'quantity' => array('type' => 'integer'),
                                                'price'    => array('type' => 'number'),
                                            ),
                                        ),
                                    ),
                                    'customFields' => array(
                                        'type'  => 'array',
                                        'items' => array(
                                            'type'       => 'object',
                                            'properties' => array(
                                                'label' => array('type' => 'string'),
                                                'value' => array('type' => 'string'),
                                            ),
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
        $appointmentId = isset($input['appointmentId']) ? McpDataHelper::toInt($input['appointmentId']) : 0;
        if ($appointmentId <= 0) {
            return new WP_Error(
                'amelia_invalid_request',
                __('Valid appointmentId (>0) is required.', 'ameliabooking'),
                array('status' => 400)
            );
        }

        try {
            $existing = McpApplicationInvoker::getContainer()
                ->get('domain.booking.appointment.repository')
                ->getByIdWithoutBookings($appointmentId);
            if ($existing === null) {
                throw new NotFoundException('Appointment not found');
            }
        } catch (NotFoundException $e) {
            return new WP_Error(
                'amelia_not_found',
                sprintf(
                    /* translators: %d: appointment ID */
                    __('Appointment ID %d not found. Use amelia/list-appointments to find valid IDs.', 'ameliabooking'),
                    $appointmentId
                ),
                array('status' => 404)
            );
        }

        $data = McpApplicationInvoker::invoke(
            GetAppointmentController::class,
            array('drawer' => 1),
            array('id' => $appointmentId, 'page' => 1),
            'GET'
        );

        if ($data instanceof WP_Error) {
            return $data;
        }

        $data        = is_array($data) ? $data : array();
        $appointment = isset($data['appointment']) && is_array($data['appointment']) ? $data['appointment'] : array();

        return array(
            'appointment' => self::projectAppointmentDetails($appointment),
        );
    }

    public function checkPermission(): bool
    {
        return McpPermissions::canReadAppointments();
    }

    /**
     * @param array<string, mixed> $appointment
     * @return array<string, mixed>
     */
    public static function projectAppointmentDetails(array $appointment): array
    {
        $service = null;
        if (isset($appointment['service']) && is_array($appointment['service'])) {
            $raw     = $appointment['service'];
            $service = array(
                'id'   => isset($raw['id']) ? McpDataHelper::toInt($raw['id']) : 0,
                'name' => isset($raw['name']) ? McpDataHelper::toString($raw['name']) : '',
            );
        }

        $employee = null;
        if (isset($appointment['employee']) && is_array($appointment['employee'])) {
            $raw      = $appointment['employee'];
            $employee = array(
                'id'        => isset($raw['id']) ? McpDataHelper::toInt($raw['id']) : 0,
                'firstName' => isset($raw['firstName']) ? McpDataHelper::toString($raw['firstName']) : '',
                'lastName'  => isset($raw['lastName']) ? McpDataHelper::toNullableString($raw['lastName']) : null,
            );
        }

        $location = null;
        if (isset($appointment['location']) && is_array($appointment['location'])) {
            $raw      = $appointment['location'];
            $location = array(
                'id'   => isset($raw['id']) ? McpDataHelper::toInt($raw['id']) : 0,
                'name' => isset($raw['name']) ? McpDataHelper::toNullableString($raw['name']) : null,
            );
        }

        $totalPrice = 0.0;
        if (isset($appointment['price']) && is_array($appointment['price']) && isset($appointment['price']['total'])) {
            $totalPrice = McpDataHelper::toFloat($appointment['price']['total']);
        }

        $start = isset($appointment['bookingStartDateTime'])
            ? McpDataHelper::toString($appointment['bookingStartDateTime'])
            : (isset($appointment['bookingStart']) ? McpDataHelper::toString($appointment['bookingStart']) : '');
        $end   = isset($appointment['bookingEndDateTime'])
            ? McpDataHelper::toString($appointment['bookingEndDateTime'])
            : (isset($appointment['bookingEnd']) ? McpDataHelper::toString($appointment['bookingEnd']) : '');

        return array(
            'id'                 => isset($appointment['id']) ? McpDataHelper::toInt($appointment['id']) : 0,
            'status'             => isset($appointment['status']) ? McpDataHelper::toString($appointment['status']) : '',
            'bookingStart'       => $start,
            'bookingEnd'         => $end,
            'note'               => isset($appointment['note'])
                ? McpDataHelper::toNullableString($appointment['note'])
                : (isset($appointment['internalNotes']) ? McpDataHelper::toNullableString($appointment['internalNotes']) : null),
            'bookedSpots'        => isset($appointment['bookedSpots']) ? McpDataHelper::toInt($appointment['bookedSpots']) : 0,
            'totalPrice'         => $totalPrice,
            'paidPrice'          => isset($appointment['paidPrice']) ? McpDataHelper::toFloat($appointment['paidPrice']) : 0.0,
            'cancelable'         => isset($appointment['cancelable']) ? McpDataHelper::toBool($appointment['cancelable']) : false,
            'reschedulable'      => isset($appointment['reschedulable']) ? McpDataHelper::toBool($appointment['reschedulable']) : false,
            'recurringCount'     => isset($appointment['recurringCount']) ? McpDataHelper::toInt($appointment['recurringCount']) : 0,
            'googleMeetLink'     => isset($appointment['googleMeetLink']) ? McpDataHelper::toNullableString($appointment['googleMeetLink']) : null,
            'zoomJoinLink'       => isset($appointment['zoomJoinLink']) ? McpDataHelper::toNullableString($appointment['zoomJoinLink']) : null,
            'microsoftTeamsLink' => isset($appointment['microsoftTeamsLink'])
                ? McpDataHelper::toNullableString($appointment['microsoftTeamsLink'])
                : null,
            'lessonSpace'        => isset($appointment['lessonSpace']) ? McpDataHelper::toNullableString($appointment['lessonSpace']) : null,
            'service'            => $service,
            'employee'           => $employee,
            'location'           => $location,
            'bookings'           => McpDataHelper::mapList(
                isset($appointment['bookings']) ? $appointment['bookings'] : array(),
                static function ($booking) {
                    $customer = null;
                    if (isset($booking['customer']) && is_array($booking['customer'])) {
                        $rawCustomer = $booking['customer'];
                        $customer    = array(
                            'id'        => isset($rawCustomer['id']) ? McpDataHelper::toInt($rawCustomer['id']) : 0,
                            'firstName' => isset($rawCustomer['firstName']) ? McpDataHelper::toString($rawCustomer['firstName']) : '',
                            'lastName'  => isset($rawCustomer['lastName']) ? McpDataHelper::toString($rawCustomer['lastName']) : '',
                            'email'     => isset($rawCustomer['email']) ? McpDataHelper::toNullableString($rawCustomer['email']) : null,
                            'phone'     => isset($rawCustomer['phone']) ? McpDataHelper::toNullableString($rawCustomer['phone']) : null,
                        );
                    }

                    $payment = null;
                    if (isset($booking['payment']) && is_array($booking['payment'])) {
                        $rawPay  = $booking['payment'];
                        $payment = array(
                            'id'         => isset($rawPay['id']) ? McpDataHelper::toNullableId($rawPay['id']) : null,
                            'status'     => isset($rawPay['status']) ? McpDataHelper::toString($rawPay['status']) : '',
                            'total'      => isset($rawPay['total']) ? McpDataHelper::toFloat($rawPay['total']) : 0.0,
                            'paid'       => isset($rawPay['paid']) ? McpDataHelper::toFloat($rawPay['paid']) : 0.0,
                            'due'        => isset($rawPay['due']) ? McpDataHelper::toFloat($rawPay['due']) : 0.0,
                            'discount'   => isset($rawPay['discount']) ? McpDataHelper::toFloat($rawPay['discount']) : 0.0,
                            'couponCode' => isset($rawPay['couponCode']) ? McpDataHelper::toNullableString($rawPay['couponCode']) : null,
                        );
                    }

                    return array(
                        'id'           => isset($booking['id']) ? McpDataHelper::toInt($booking['id']) : 0,
                        'status'       => isset($booking['status']) ? McpDataHelper::toString($booking['status']) : '',
                        'persons'      => isset($booking['bookedSpots'])
                            ? McpDataHelper::toInt($booking['bookedSpots'], 1)
                            : (isset($booking['persons']) ? McpDataHelper::toInt($booking['persons'], 1) : 1),
                        'duration'     => isset($booking['duration']) ? McpDataHelper::toInt($booking['duration']) : 0,
                        'customer'     => $customer,
                        'payment'      => $payment,
                        'extras'       => McpDataHelper::mapList(
                            isset($booking['extras']) ? $booking['extras'] : array(),
                            static function ($extra) {
                                return array(
                                    'extraId'  => isset($extra['extraId']) ? McpDataHelper::toInt($extra['extraId']) : 0,
                                    'name'     => isset($extra['name']) ? McpDataHelper::toNullableString($extra['name']) : null,
                                    'quantity' => isset($extra['quantity']) ? McpDataHelper::toInt($extra['quantity'], 1) : 1,
                                    'price'    => isset($extra['price']) ? McpDataHelper::toFloat($extra['price']) : 0.0,
                                );
                            }
                        ),
                        'customFields' => McpDataHelper::mapList(
                            isset($booking['customFields']) ? array_values((array) $booking['customFields']) : array(),
                            static function ($cf) {
                                $encoded = isset($cf['value']) && !is_scalar($cf['value']) ? wp_json_encode($cf['value']) : false;

                                return array(
                                    'label' => isset($cf['label']) ? McpDataHelper::toString($cf['label']) : '',
                                    'value' => isset($cf['value'])
                                        ? (is_scalar($cf['value']) ? McpDataHelper::toString($cf['value']) : (is_string($encoded) ? $encoded : ''))
                                        : '',
                                );
                            }
                        ),
                    );
                }
            ),
        );
    }
}
