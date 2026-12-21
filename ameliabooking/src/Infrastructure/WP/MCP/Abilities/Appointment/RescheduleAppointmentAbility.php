<?php

/**
 * @copyright © Melograno Ventures. All rights reserved.
 * @licence   See LICENCE.md for license details.
 */

declare(strict_types=1);

namespace AmeliaBooking\Infrastructure\WP\MCP\Abilities\Appointment;

use AmeliaBooking\Application\Controller\Booking\Appointment\UpdateAppointmentTimeController;
use AmeliaBooking\Infrastructure\Common\Exceptions\NotFoundException;
use AmeliaBooking\Infrastructure\WP\MCP\Abilities\AbstractAmeliaAbility;
use AmeliaBooking\Infrastructure\WP\MCP\Resources\AppointmentCardAppResource;
use AmeliaBooking\Infrastructure\WP\MCP\Support\McpApplicationInvoker;
use AmeliaBooking\Infrastructure\WP\MCP\Support\McpDataHelper;
use AmeliaBooking\Infrastructure\WP\MCP\Support\McpPermissions;
use DateTimeZone;
use WP_Error;

class RescheduleAppointmentAbility extends AbstractAmeliaAbility
{
    public function getName(): string
    {
        return 'amelia/reschedule-appointment';
    }

    protected function getLabel(): string
    {
        return __('Reschedule Appointment', 'ameliabooking');
    }

    protected function getDescription(): string
    {
        return __(
            'Use when the user wants to move or reschedule an existing appointment to a new date/time.' .
            ' Call amelia/list-appointments first to find appointmentId, and amelia/check-availability' .
            ' (passing excludeAppointmentId) to verify the new slot is open. ALWAYS confirm the new date/time with the user before calling.',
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
                    'description' => 'Appointment ID to reschedule (required). Confirm with the user before submitting.',
                ),
                'bookingStart'  => array(
                    'type'        => 'string',
                    'pattern'     => '^\d{4}-\d{2}-\d{2} \d{2}:\d{2}$',
                    'description' => 'New start date and time in YYYY-MM-DD HH:mm format (required). Confirm with the user before submitting.',
                ),
                'timeZone'      => array(
                    'type'        => 'string',
                    'description' => 'Optional IANA timezone of bookingStart (defaults to the WordPress site timezone).',
                ),
                'language'      => AppointmentCardAppResource::languageSchemaProperty(),
            ),
            'required'             => array('appointmentId', 'bookingStart'),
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
                    'type'       => array('object', 'null'),
                    'properties' => array(
                        'id'           => array('type' => 'integer'),
                        'serviceId'    => array('type' => 'integer'),
                        'providerId'   => array('type' => 'integer'),
                        'locationId'   => array('type' => array('integer', 'null')),
                        'bookingStart' => array('type' => 'string'),
                        'bookingEnd'   => array('type' => 'string'),
                        'status'       => array('type' => 'string'),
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
        $bookingStart  = isset($input['bookingStart'])
            ? sanitize_text_field(McpDataHelper::toString($input['bookingStart']))
            : '';

        if ($appointmentId <= 0 || McpDataHelper::parseDateTime($bookingStart, 'Y-m-d H:i', wp_timezone()) === null) {
            return new WP_Error(
                'amelia_invalid_request',
                __('Valid appointmentId (>0) and bookingStart (YYYY-MM-DD HH:mm) are required.', 'ameliabooking'),
                array('status' => 400)
            );
        }

        $body = array(
            'bookingStart' => $bookingStart,
        );

        $rawTz = isset($input['timeZone']) ? sanitize_text_field(McpDataHelper::toString($input['timeZone'])) : '';
        if ($rawTz !== '') {
            if (!in_array($rawTz, DateTimeZone::listIdentifiers(), true)) {
                return new WP_Error(
                    'amelia_invalid_timezone',
                    sprintf(
                        /* translators: %s: invalid timezone */
                        __('Invalid IANA timeZone "%s".', 'ameliabooking'),
                        $rawTz
                    ),
                    array('status' => 400)
                );
            }
            $body['timeZone'] = $rawTz;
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
            UpdateAppointmentTimeController::class,
            $body,
            array('id' => $appointmentId)
        );

        if ($data instanceof WP_Error) {
            return $data;
        }

        $data        = is_array($data) ? $data : array();
        $appointment = null;

        if (isset($data['appointment']) && is_array($data['appointment'])) {
            $raw         = $data['appointment'];
            $appointment = array(
                'id'           => isset($raw['id']) ? McpDataHelper::toInt($raw['id'], $appointmentId) : $appointmentId,
                'serviceId'    => isset($raw['serviceId']) ? McpDataHelper::toInt($raw['serviceId']) : 0,
                'providerId'   => isset($raw['providerId']) ? McpDataHelper::toInt($raw['providerId']) : 0,
                'locationId'   => isset($raw['locationId']) ? McpDataHelper::toNullableId($raw['locationId']) : null,
                'bookingStart' => isset($raw['bookingStart']) ? McpDataHelper::toString($raw['bookingStart']) : $bookingStart,
                'bookingEnd'   => isset($raw['bookingEnd']) ? McpDataHelper::toString($raw['bookingEnd']) : '',
                'status'       => isset($raw['status']) ? McpDataHelper::toString($raw['status']) : '',
            );
        }

        return array(
            'appointment' => $appointment,
        );
    }

    public function checkPermission(): bool
    {
        return McpPermissions::canRescheduleAppointments();
    }
}
