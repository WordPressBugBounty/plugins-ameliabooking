<?php

/**
 * @copyright © Melograno Ventures. All rights reserved.
 * @licence   See LICENCE.md for license details.
 */

declare(strict_types=1);

namespace AmeliaBooking\Infrastructure\WP\MCP\Abilities\Event;

use AmeliaBooking\Application\Controller\Booking\Event\UpdateEventStatusController;
use AmeliaBooking\Domain\Common\Exceptions\InvalidArgumentException;
use AmeliaBooking\Domain\Entity\Booking\Event\Event;
use AmeliaBooking\Infrastructure\Common\Exceptions\NotFoundException;
use AmeliaBooking\Infrastructure\WP\MCP\Abilities\AbstractAmeliaAbility;
use AmeliaBooking\Infrastructure\WP\MCP\Support\McpApplicationInvoker;
use AmeliaBooking\Infrastructure\WP\MCP\Support\McpDataHelper;
use AmeliaBooking\Infrastructure\WP\MCP\Support\McpPermissions;
use WP_Error;

class UpdateEventStatusAbility extends AbstractAmeliaAbility
{
    private const ALLOWED_STATUSES = array('approved', 'rejected', 'canceled');

    public function getName(): string
    {
        return 'amelia/update-event-status';
    }

    protected function getLabel(): string
    {
        return __('Update Event Status', 'ameliabooking');
    }

    protected function getDescription(): string
    {
        return __(
            'Use when the user wants to cancel/reject an event or re-open/approve a canceled event.' .
            ' Supports applyGlobally=true for recurring event series. Use amelia/list-events first to find eventId,' .
            ' and ALWAYS confirm the status change with the user before calling.',
            'ameliabooking'
        );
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
                'eventId'       => array(
                    'type'        => 'integer',
                    'minimum'     => 1,
                    'description' => 'Event ID (required). Use amelia/list-events to find IDs.',
                ),
                'status'        => array(
                    'type'        => 'string',
                    'enum'        => self::ALLOWED_STATUSES,
                    'description' => 'Target event status: "approved" (open/active), "rejected", or "canceled".',
                ),
                'applyGlobally' => array(
                    'type'        => 'boolean',
                    'description' => 'When true on a recurring event, applies the status change to following recurrences. Default: false.',
                ),
            ),
            'required'             => array('eventId', 'status'),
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
                'eventId'           => array('type' => 'integer'),
                'status'            => array('type' => 'string'),
                'applyGlobally'     => array('type' => 'boolean'),
                'updatedEventsCount' => array('type' => 'integer'),
                'message'           => array('type' => array('string', 'null')),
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
        $status  = isset($input['status']) ? sanitize_text_field(McpDataHelper::toString($input['status'])) : '';

        if ($eventId <= 0 || !in_array($status, self::ALLOWED_STATUSES, true)) {
            return new WP_Error(
                'amelia_invalid_request',
                __('Valid eventId (>0) and status ("approved", "rejected", or "canceled") are required.', 'ameliabooking'),
                array('status' => 400)
            );
        }

        $applyGlobally = isset($input['applyGlobally']) ? McpDataHelper::toBool($input['applyGlobally']) : false;

        try {
            $existing = McpApplicationInvoker::getContainer()
                ->get('domain.booking.event.repository')
                ->getById($eventId);
            if (!$existing instanceof Event) {
                throw new NotFoundException('Event not found');
            }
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
            UpdateEventStatusController::class,
            array(
                'status'        => $status,
                'applyGlobally' => $applyGlobally,
            ),
            array('id' => $eventId)
        );

        if ($data instanceof WP_Error) {
            return $data;
        }

        $data          = is_array($data) ? $data : array();
        $updatedEvents = isset($data['events']) && is_array($data['events']) ? $data['events'] : array();

        return array(
            'eventId'            => $eventId,
            'status'             => isset($data['status']) ? McpDataHelper::toString($data['status'], $status) : $status,
            'applyGlobally'      => $applyGlobally,
            'updatedEventsCount' => count($updatedEvents),
            'message'            => isset($data['message']) ? McpDataHelper::toNullableString($data['message']) : null,
        );
    }

    public function checkPermission(): bool
    {
        return McpPermissions::canUpdateEventStatus();
    }
}
