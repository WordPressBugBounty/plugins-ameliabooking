<?php

/**
 * @copyright © Melograno Ventures. All rights reserved.
 * @licence   See LICENCE.md for license details.
 */

declare(strict_types=1);

namespace AmeliaBooking\Infrastructure\WP\MCP\Abilities\Appointment;

use AmeliaBooking\Application\Controller\Booking\Appointment\UpdateBookingStatusController;
use AmeliaBooking\Application\Controller\Booking\Event\UpdateEventBookingController;
use AmeliaBooking\Domain\Entity\Entities;
use AmeliaBooking\Infrastructure\Common\Exceptions\NotFoundException;
use AmeliaBooking\Infrastructure\WP\MCP\Abilities\AbstractAmeliaAbility;
use AmeliaBooking\Infrastructure\WP\MCP\Resources\AppointmentCardAppResource;
use AmeliaBooking\Infrastructure\WP\MCP\Support\McpApplicationInvoker;
use AmeliaBooking\Infrastructure\WP\MCP\Support\McpDataHelper;
use AmeliaBooking\Infrastructure\WP\MCP\Support\McpPermissions;
use Throwable;
use WP_Error;

class CancelBookingAbility extends AbstractAmeliaAbility
{
    public function getName(): string
    {
        return 'amelia/cancel-booking';
    }

    protected function getLabel(): string
    {
        return __('Cancel Booking', 'ameliabooking');
    }

    protected function getDescription(): string
    {
        return __(
            'Use when the user wants to cancel, remove, or undo a booking.' .
            ' ALWAYS ask the user explicitly to confirm before calling:' .
            ' "Are you sure you want to cancel booking ID {bookingId}? This cannot be undone."',
            'ameliabooking'
        );
    }

    protected function getCategory(): string
    {
        return self::CATEGORY_WRITE;
    }

    protected function isDestructive(): bool
    {
        return true;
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
                'bookingId' => array(
                    'type'        => 'integer',
                    'description' => 'The ID of the customer booking to cancel. Confirm this ID with the user before submitting.',
                ),
                'type'      => array(
                    'type'        => 'string',
                    'enum'        => array('appointment', 'event'),
                    'description' => 'Type of the booking to cancel: "appointment" or "event". Default: "appointment".',
                ),
                'language'  => AppointmentCardAppResource::languageSchemaProperty(),
            ),
            'required'             => array('bookingId'),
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
                'type'                     => array('type' => 'string', 'description' => '"appointment" or "event"'),
                'status'                   => array('type' => array('string', 'null'), 'description' => 'The new booking status, e.g. "canceled"'),
                'message'                  => array('type' => array('string', 'null'), 'description' => 'Human-readable confirmation message'),
                'appointment'              => array(
                    'type'        => array('object', 'null'),
                    'description' => 'Updated appointment (present when type is "appointment")',
                    'properties'  => array(
                        'id'           => array('type' => 'integer'),
                        'serviceId'    => array('type' => 'integer'),
                        'providerId'   => array('type' => 'integer'),
                        'bookingStart' => array('type' => 'string'),
                        'bookingEnd'   => array('type' => 'string'),
                        'status'       => array('type' => 'string'),
                    ),
                ),
                'event'                    => array(
                    'type'        => array('object', 'null'),
                    'description' => 'Updated event (present when type is "event")',
                    'properties'  => array(
                        'id'     => array('type' => 'integer'),
                        'name'   => array('type' => array('string', 'null')),
                        'status' => array(
                            'type'        => array('string', 'null'),
                            'description' => 'Raw event status; see newEventStatus for computed display status',
                        ),
                    ),
                ),
                'newEventStatus'           => array(
                    'type'        => array('string', 'null'),
                    'description' => 'Computed event display status after cancellation (event bookings only)',
                ),
                'bookingStatusChanged'     => array('type' => 'boolean'),
                'booking'                  => array(
                    'type'        => array('object', 'null'),
                    'description' => 'The canceled CustomerBooking record',
                    'properties'  => array(
                        'id'         => array('type' => 'integer'),
                        'customerId' => array('type' => 'integer'),
                        'status'     => array('type' => 'string'),
                    ),
                ),
                'appointmentStatusChanged' => array('type' => 'boolean'),
                'updateBookingUnavailable' => array(
                    'type'        => 'boolean',
                    'description' => 'True when cancellation is not allowed (outside window or capacity constraint)',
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
        $bookingId = isset($input['bookingId']) ? McpDataHelper::toInt($input['bookingId']) : 0;
        if ($bookingId <= 0) {
            return new WP_Error(
                'amelia_invalid_request',
                __('Valid bookingId (>0) is required.', 'ameliabooking'),
                array('status' => 400)
            );
        }

        $rawType = isset($input['type']) ? sanitize_text_field(McpDataHelper::toString($input['type'])) : '';
        $type    = in_array($rawType, array('appointment', 'event'), true) ? $rawType : 'appointment';

        if ($type === Entities::EVENT) {
            if (!McpPermissions::canWriteEvents()) {
                return new WP_Error(
                    'amelia_forbidden',
                    __('You are not allowed to cancel event bookings.', 'ameliabooking'),
                    array('status' => 403)
                );
            }

            try {
                $event = McpApplicationInvoker::getContainer()
                    ->get('domain.booking.event.repository')
                    ->getByBookingId($bookingId);
            } catch (NotFoundException $e) {
                $event = null;
            } catch (Throwable $e) {
                return McpApplicationInvoker::commandFailed($e);
            }

            if (!$event) {
                return new WP_Error(
                    'amelia_not_found',
                    sprintf(
                        /* translators: %d: event booking ID */
                        __('Event booking ID %d not found.', 'ameliabooking'),
                        $bookingId
                    ),
                    array('status' => 404)
                );
            }

            $data = McpApplicationInvoker::invoke(
                UpdateEventBookingController::class,
                array(
                    'bookings' => array(
                        array(
                            'id'     => $bookingId,
                            'status' => 'canceled',
                        ),
                    ),
                ),
                array('id' => $bookingId)
            );
        } else {
            $data = McpApplicationInvoker::invoke(
                UpdateBookingStatusController::class,
                array(
                    'status' => 'canceled',
                    'type'   => $type,
                ),
                array('id' => $bookingId)
            );
        }

        if ($data instanceof WP_Error) {
            return $data;
        }

        return self::projectCancelResult(is_array($data) ? $data : array(), $type);
    }

    public function checkPermission(): bool
    {
        return McpPermissions::canCancelBookings();
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public static function projectCancelResult(array $data, string $fallbackType = 'appointment'): array
    {
        $appointment = null;
        if (isset($data['appointment']) && is_array($data['appointment'])) {
            $raw         = $data['appointment'];
            $appointment = array(
                'id'           => isset($raw['id']) ? McpDataHelper::toInt($raw['id']) : 0,
                'serviceId'    => isset($raw['serviceId']) ? McpDataHelper::toInt($raw['serviceId']) : 0,
                'providerId'   => isset($raw['providerId']) ? McpDataHelper::toInt($raw['providerId']) : 0,
                'bookingStart' => isset($raw['bookingStart']) ? McpDataHelper::toString($raw['bookingStart']) : '',
                'bookingEnd'   => isset($raw['bookingEnd']) ? McpDataHelper::toString($raw['bookingEnd']) : '',
                'status'       => isset($raw['status']) ? McpDataHelper::toString($raw['status']) : '',
            );
        }

        $event = null;
        if (isset($data['event']) && is_array($data['event'])) {
            $raw   = $data['event'];
            $event = array(
                'id'     => isset($raw['id']) ? McpDataHelper::toInt($raw['id']) : 0,
                'name'   => isset($raw['name']) ? McpDataHelper::toNullableString($raw['name']) : null,
                'status' => isset($raw['status']) ? McpDataHelper::toNullableString($raw['status']) : null,
            );
        }

        $booking = null;
        if (isset($data['booking']) && is_array($data['booking'])) {
            $raw     = $data['booking'];
            $booking = array(
                'id'         => isset($raw['id']) ? McpDataHelper::toInt($raw['id']) : 0,
                'customerId' => isset($raw['customerId']) ? McpDataHelper::toInt($raw['customerId']) : 0,
                'status'     => isset($raw['status']) ? McpDataHelper::toString($raw['status']) : '',
            );
        }

        $status = isset($data['status'])
            ? McpDataHelper::toNullableString($data['status'])
            : ($booking !== null && $booking['status'] !== '' ? $booking['status'] : null);
        $message = isset($data['message']) ? McpDataHelper::toNullableString($data['message']) : null;

        // The admin UI appends the status itself to "Booking status has been changed to ".
        if ($message !== null && $status !== null && $message !== rtrim($message)) {
            $message .= $status;
        }

        if ($message === null && $status !== null) {
            $message = sprintf(
                /* translators: %s: booking status */
                __('Booking status has been changed to %s', 'ameliabooking'),
                $status
            );
        }

        // Appointment cancellations do not report the flag; the saved booking status tells whether it changed.
        $bookingStatusChanged = isset($data['bookingStatusChanged'])
            ? McpDataHelper::toBool($data['bookingStatusChanged'])
            : ($booking !== null && $status !== null && $booking['status'] === $status);

        return array(
            'type'                     => isset($data['type']) ? McpDataHelper::toString($data['type'], $fallbackType) : $fallbackType,
            'status'                   => $status,
            'message'                  => $message,
            'appointment'              => $appointment,
            'event'                    => $event,
            'newEventStatus'           => isset($data['newEventStatus']) ? McpDataHelper::toNullableString($data['newEventStatus']) : null,
            'bookingStatusChanged'     => $bookingStatusChanged,
            'booking'                  => $booking,
            'appointmentStatusChanged' => isset($data['appointmentStatusChanged'])
                ? McpDataHelper::toBool($data['appointmentStatusChanged'])
                : false,
            'updateBookingUnavailable' => isset($data['updateBookingUnavailable'])
                ? McpDataHelper::toBool($data['updateBookingUnavailable'])
                : false,
        );
    }
}
