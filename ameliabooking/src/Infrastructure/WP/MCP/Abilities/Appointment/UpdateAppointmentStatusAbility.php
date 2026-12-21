<?php

/**
 * @copyright © Melograno Ventures. All rights reserved.
 * @licence   See LICENCE.md for license details.
 */

declare(strict_types=1);

namespace AmeliaBooking\Infrastructure\WP\MCP\Abilities\Appointment;

use AmeliaBooking\Application\Controller\Booking\Appointment\UpdateAppointmentStatusController;
use AmeliaBooking\Infrastructure\Common\Exceptions\NotFoundException;
use AmeliaBooking\Infrastructure\WP\MCP\Abilities\AbstractAmeliaAbility;
use AmeliaBooking\Infrastructure\WP\MCP\Resources\AppointmentCardAppResource;
use AmeliaBooking\Infrastructure\WP\MCP\Support\McpApplicationInvoker;
use AmeliaBooking\Infrastructure\WP\MCP\Support\McpDataHelper;
use AmeliaBooking\Infrastructure\WP\MCP\Support\McpPermissions;
use WP_Error;

class UpdateAppointmentStatusAbility extends AbstractAmeliaAbility
{
    private const BASE_STATUSES = array('approved', 'pending', 'canceled', 'rejected');

    /**
     * @return array<int, string>
     */
    private static function getAllowedStatuses(): array
    {
        $statuses = self::BASE_STATUSES;
        if (McpPermissions::isNoShowAvailable()) {
            $statuses[] = 'no-show';
        }

        return $statuses;
    }

    public function getName(): string
    {
        return 'amelia/update-appointment-status';
    }

    protected function getLabel(): string
    {
        return __('Update Appointment Status', 'ameliabooking');
    }

    protected function getDescription(): string
    {
        return __(
            'Use when the user wants to approve a pending appointment, reject it, mark it as no-show,' .
            ' or change the status of an entire appointment. Use amelia/list-appointments to find appointmentId,' .
            ' and confirm the target status with the user before calling.',
            'ameliabooking'
        );
    }

    /**
     * @return array<string, mixed>
     */
    protected function getMcpMeta(): array
    {
        return AppointmentCardAppResource::toolMeta();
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
        return array(
            'type'                 => 'object',
            'properties'           => array(
                'appointmentId' => array(
                    'type'        => 'integer',
                    'minimum'     => 1,
                    'description' => 'Appointment ID (required). Use amelia/list-appointments to find IDs.',
                ),
                'status'        => array(
                    'type'        => 'string',
                    'enum'        => self::getAllowedStatuses(),
                    'description' => McpPermissions::isNoShowAvailable()
                        ? 'Target appointment status: "approved", "pending", "canceled", "rejected", or "no-show".'
                        : 'Target appointment status: "approved", "pending", "canceled", or "rejected".',
                ),
                'language'      => AppointmentCardAppResource::languageSchemaProperty(),
            ),
            'required'             => array('appointmentId', 'status'),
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
                        'bookingStart' => array('type' => 'string'),
                        'bookingEnd'   => array('type' => 'string'),
                        'status'       => array('type' => 'string'),
                    ),
                ),
                'status'      => array('type' => 'string'),
                'oldStatus'   => array('type' => array('string', 'null')),
                'message'     => array('type' => array('string', 'null')),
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
        $status        = isset($input['status']) ? sanitize_text_field(McpDataHelper::toString($input['status'])) : '';

        if ($status === 'no-show' && !McpPermissions::isNoShowAvailable()) {
            return new WP_Error(
                'amelia_feature_unavailable',
                __('The "no-show" status is not available or enabled in your current Amelia setup.', 'ameliabooking'),
                array('status' => 403)
            );
        }

        if ($appointmentId <= 0 || !in_array($status, self::getAllowedStatuses(), true)) {
            return new WP_Error(
                'amelia_invalid_request',
                __('Valid appointmentId (>0) and allowed status are required.', 'ameliabooking'),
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
            UpdateAppointmentStatusController::class,
            array('status' => $status),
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
                'bookingStart' => isset($raw['bookingStart']) ? McpDataHelper::toString($raw['bookingStart']) : '',
                'bookingEnd'   => isset($raw['bookingEnd']) ? McpDataHelper::toString($raw['bookingEnd']) : '',
                'status'       => isset($raw['status']) ? McpDataHelper::toString($raw['status'], $status) : $status,
            );
        }

        return array(
            'appointment' => $appointment,
            'status'      => isset($data['status']) ? McpDataHelper::toString($data['status'], $status) : $status,
            'oldStatus'   => isset($data['oldStatus']) ? McpDataHelper::toNullableString($data['oldStatus']) : null,
            'message'     => isset($data['message']) ? McpDataHelper::toNullableString($data['message']) : null,
        );
    }

    public function checkPermission(): bool
    {
        return McpPermissions::canUpdateAppointmentStatus();
    }
}
