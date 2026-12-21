<?php

/**
 * @copyright © Melograno Ventures. All rights reserved.
 * @licence   See LICENCE.md for license details.
 */

declare(strict_types=1);

namespace AmeliaBooking\Infrastructure\WP\MCP\Abilities\Event;

use AmeliaBooking\Application\Controller\Booking\Event\UpdateEventController;
use AmeliaBooking\Domain\Entity\Booking\Event\Event;
use AmeliaBooking\Infrastructure\Common\Exceptions\NotFoundException;
use AmeliaBooking\Infrastructure\WP\MCP\Abilities\AbstractAmeliaAbility;
use AmeliaBooking\Infrastructure\WP\MCP\Support\McpApplicationInvoker;
use AmeliaBooking\Infrastructure\WP\MCP\Support\McpDataHelper;
use AmeliaBooking\Infrastructure\WP\MCP\Support\McpPermissions;
use Throwable;
use WP_Error;

class UpdateEventAbility extends AbstractAmeliaAbility
{
    public function getName(): string
    {
        return 'amelia/update-event';
    }

    protected function getLabel(): string
    {
        return __('Update Event', 'ameliabooking');
    }

    protected function getDescription(): string
    {
        return __(
            'Use when the user wants to edit an existing event\'s name, start/end date-time, price, capacity,' .
            ' description, color, visibility, location, or assigned staff. Only pass the fields to change;' .
            ' omitted fields and existing attendee bookings/integrations are preserved. ALWAYS confirm changes before calling.',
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
        $properties = array(
            'eventId'     => array(
                'type'        => 'integer',
                'minimum'     => 1,
                'description' => 'Event ID to update (required). Use amelia/list-events to find IDs.',
            ),
            'name'        => array(
                'type'        => 'string',
                'description' => 'Updated event name.',
            ),
            'periodStart' => array(
                'type'        => 'string',
                'pattern'     => '^\d{4}-\d{2}-\d{2} \d{2}:\d{2}(:\d{2})?$',
                'description' => 'Updated primary period start date/time in YYYY-MM-DD HH:mm format.',
            ),
            'periodEnd'   => array(
                'type'        => 'string',
                'pattern'     => '^\d{4}-\d{2}-\d{2} \d{2}:\d{2}(:\d{2})?$',
                'description' => 'Updated primary period end date/time in YYYY-MM-DD HH:mm format.',
            ),
            'price'       => array(
                'type'        => 'number',
                'minimum'     => 0,
                'description' => 'Updated event price.',
            ),
            'maxCapacity' => array(
                'type'        => 'integer',
                'minimum'     => 1,
                'description' => 'Updated maximum capacity.',
            ),
            'description' => array(
                'type'        => 'string',
                'description' => 'Updated public event description (pass "" to clear).',
            ),
            'color'       => array(
                'type'        => 'string',
                'description' => 'Updated hex color (e.g. "#1a84ee").',
            ),
        );

        if (McpPermissions::isStarterAvailable()) {
            $properties['show'] = array(
                'type'        => 'boolean',
                'description' => 'Whether to display the event on frontend booking forms.',
            );
        }

        $isAuthenticatedProvider = get_current_user_id() > 0 && McpPermissions::isProvider();
        if (McpPermissions::isMultipleEmployeesAvailable() && !$isAuthenticatedProvider) {
            $properties['providerIds'] = array(
                'type'        => 'array',
                'items'       => array('type' => 'integer'),
                'description' => 'Updated list of assigned employee/provider IDs.',
            );
        }

        if (McpPermissions::isLocationsAvailable()) {
            $properties['locationId'] = array(
                'type'        => 'integer',
                'minimum'     => 0,
                'description' => 'Updated location ID (pass 0 to clear location).',
            );
        }

        if (McpPermissions::isDepositAvailable()) {
            $properties['depositPayment'] = array(
                'type'        => 'string',
                'enum'        => array('disabled', 'fixed', 'percentage'),
                'description' => 'Updated deposit payment type ("disabled", "fixed", or "percentage").',
            );
            $properties['deposit']        = array(
                'type'        => 'number',
                'minimum'     => 0,
                'description' => 'Updated deposit amount.',
            );
        }

        if (McpPermissions::isRecurringEventsAvailable()) {
            $properties['applyGlobally'] = array(
                'type'        => 'boolean',
                'description' => 'Apply changes to future occurrences when the event is part of a recurring series. Default: false.',
            );
        }
        $properties['notifyParticipants'] = array(
            'type'        => 'boolean',
            'description' => 'Notify booked attendees about updated event details. Default: false.',
        );

        return array(
            'type'                 => 'object',
            'properties'           => $properties,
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
                'events'        => array(
                    'type'  => 'array',
                    'items' => array(
                        'type'       => 'object',
                        'properties' => array(
                            'id'          => array('type' => 'integer'),
                            'name'        => array('type' => 'string'),
                            'price'       => array('type' => 'number'),
                            'maxCapacity' => array('type' => 'integer'),
                            'color'       => array('type' => array('string', 'null')),
                            'show'        => array('type' => 'boolean'),
                            'status'      => array('type' => 'string'),
                            'periods'     => array(
                                'type'  => 'array',
                                'items' => array(
                                    'type'       => 'object',
                                    'properties' => array(
                                        'periodStart' => array('type' => 'string'),
                                        'periodEnd'   => array('type' => 'string'),
                                    ),
                                ),
                            ),
                        ),
                    ),
                ),
                'updatedFields' => array(
                    'type'  => 'array',
                    'items' => array('type' => 'string'),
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
                'amelia_invalid_event',
                __('Valid eventId (>0) is required.', 'ameliabooking'),
                array('status' => 400)
            );
        }

        if (array_key_exists('show', $input) && !McpPermissions::isStarterAvailable()) {
            return new WP_Error(
                'amelia_feature_unavailable',
                __('Event frontend visibility toggles are not available in your current Amelia plan.', 'ameliabooking'),
                array('status' => 403)
            );
        }

        if (!empty($input['applyGlobally']) && !McpPermissions::isRecurringEventsAvailable()) {
            return new WP_Error(
                'amelia_feature_unavailable',
                __('Recurring events are not available or enabled in your current Amelia plan.', 'ameliabooking'),
                array('status' => 403)
            );
        }

        if (array_key_exists('locationId', $input) && !McpPermissions::isLocationsAvailable()) {
            return new WP_Error(
                'amelia_feature_unavailable',
                __('Locations are not available in your current Amelia plan.', 'ameliabooking'),
                array('status' => 403)
            );
        }

        if (
            (array_key_exists('depositPayment', $input) || array_key_exists('deposit', $input))
            && !McpPermissions::isDepositAvailable()
        ) {
            return new WP_Error(
                'amelia_feature_unavailable',
                __('Deposit payments are not available or enabled in your current Amelia setup.', 'ameliabooking'),
                array('status' => 403)
            );
        }

        $container = McpApplicationInvoker::getContainer();

        try {
            $oldEvent = $container->get('application.booking.event.service')->getEventById(
                $eventId,
                array(
                    'fetchEventsPeriods'    => true,
                    'fetchEventsTickets'    => true,
                    'fetchEventsTags'       => true,
                    'fetchEventsProviders'  => true,
                    'fetchEventsImages'     => true,
                    'fetchBookings'         => true,
                    'fetchBookingsTickets'  => true,
                    'fetchBookingsUsers'    => true,
                    'fetchBookingsPayments' => true,
                )
            );
            if (!$oldEvent instanceof Event) {
                throw new NotFoundException('Event not found');
            }
        } catch (Throwable $e) {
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

        $oldEventArray = $oldEvent->toArray();

        if (McpPermissions::isProvider()) {
            $ownProviderId = McpPermissions::getCurrentAmeliaUserId();
            /** @var \AmeliaBooking\Domain\ValueObjects\Number\Integer\Id|null $organizerIdVo */
            $organizerIdVo = $oldEvent->getOrganizerId();
            $organizerId   = $organizerIdVo !== null ? (int) $organizerIdVo->getValue() : null;
            $isAssigned    = $ownProviderId !== null && (
                $oldEvent->getProviders()->keyExists($ownProviderId)
                || $organizerId === $ownProviderId
            );
            if (!$isAssigned) {
                return new WP_Error(
                    'amelia_forbidden',
                    __('Employees can only update events they are assigned to or organize.', 'ameliabooking'),
                    array('status' => 403)
                );
            }
            if (array_key_exists('providerIds', $input)) {
                return new WP_Error(
                    'amelia_forbidden',
                    __('Employees cannot reassign event staff.', 'ameliabooking'),
                    array('status' => 403)
                );
            }
            if (
                !empty($input['applyGlobally'])
                && (!empty($oldEventArray['parentId']) || !empty($oldEventArray['recurring']))
            ) {
                return new WP_Error(
                    'amelia_forbidden',
                    __('Employees cannot apply global updates across recurring event series.', 'ameliabooking'),
                    array('status' => 403)
                );
            }
        }

        $merged = self::mergeEventUpdatePayload($oldEventArray, $input);
        if ($merged instanceof WP_Error) {
            return $merged;
        }

        $data = McpApplicationInvoker::invoke(
            UpdateEventController::class,
            $merged['payload'],
            array('id' => $eventId)
        );

        if ($data instanceof WP_Error) {
            return $data;
        }

        $data = is_array($data) ? $data : array();

        return array(
            'events'        => CreateEventAbility::projectCreatedEvents(self::collectUpdatedEvents($data, $eventId)),
            'updatedFields' => $merged['updatedFields'],
        );
    }

    /**
     * UpdateEventCommandHandler returns the events grouped by what happened to them
     * (rescheduled, added, deleted, cloned, edited). "cloned" holds the state before the change and
     * "edited" holds entity objects, so only the rescheduled and added events are taken, and the
     * updated event itself is read back, so the response shows the saved values.
     *
     * @param array<string, mixed> $data
     * @return array<int, array<string, mixed>>
     */
    private static function collectUpdatedEvents(array $data, int $eventId): array
    {
        $byId   = array();
        $groups = isset($data['events']) && is_array($data['events']) ? $data['events'] : array();

        foreach (array('rescheduled', 'added') as $group) {
            if (empty($groups[$group]) || !is_array($groups[$group])) {
                continue;
            }

            foreach ($groups[$group] as $event) {
                $id = is_array($event) && isset($event['id']) ? McpDataHelper::toInt($event['id']) : 0;
                if ($id > 0) {
                    $byId[$id] = $event;
                }
            }
        }

        try {
            $saved = McpApplicationInvoker::getContainer()
                ->get('domain.booking.event.repository')
                ->getById($eventId);
            if (is_object($saved) && method_exists($saved, 'toArray')) {
                $byId = array($eventId => $saved->toArray()) + $byId;
            }
        } catch (Throwable $e) {
            // Keep whatever the handler returned.
        }

        return array_values($byId);
    }

    public function checkPermission(): bool
    {
        return McpPermissions::canWriteEvents();
    }

    /**
     * @param array<string, mixed> $existing
     * @param array<string, mixed> $input
     * @return array{payload: array<string, mixed>, updatedFields: array<int, string>}|WP_Error
     */
    public static function mergeEventUpdatePayload(array $existing, array $input)
    {
        $payload       = $existing;
        $updatedFields = array();
        $tz            = wp_timezone();

        if (array_key_exists('name', $input)) {
            $name = sanitize_text_field(trim(McpDataHelper::toString($input['name'])));
            if ($name === '') {
                return new WP_Error(
                    'amelia_invalid_event',
                    __('Event name cannot be empty.', 'ameliabooking'),
                    array('status' => 400)
                );
            }
            $payload['name'] = $name;
            $updatedFields[] = 'name';
        }

        $periods     = isset($payload['periods']) && is_array($payload['periods']) ? array_values($payload['periods']) : array();
        $firstPeriod = isset($periods[0]) && is_array($periods[0]) ? $periods[0] : array();

        if (array_key_exists('periodStart', $input) || array_key_exists('periodEnd', $input)) {
            $currentStartRaw = isset($firstPeriod['periodStart']) ? McpDataHelper::toString($firstPeriod['periodStart']) : '';
            $currentEndRaw   = isset($firstPeriod['periodEnd']) ? McpDataHelper::toString($firstPeriod['periodEnd']) : '';

            $newStart = array_key_exists('periodStart', $input)
                ? sanitize_text_field(trim(McpDataHelper::toString($input['periodStart'])))
                : substr($currentStartRaw, 0, 16);
            $newEnd   = array_key_exists('periodEnd', $input)
                ? sanitize_text_field(trim(McpDataHelper::toString($input['periodEnd'])))
                : substr($currentEndRaw, 0, 16);

            $startDt = McpDataHelper::parseDateTime($newStart, 'Y-m-d H:i', $tz)
                ?: McpDataHelper::parseDateTime($newStart, 'Y-m-d H:i:s', $tz);
            $endDt   = McpDataHelper::parseDateTime($newEnd, 'Y-m-d H:i', $tz)
                ?: McpDataHelper::parseDateTime($newEnd, 'Y-m-d H:i:s', $tz);

            if ($startDt === null || $endDt === null || $startDt >= $endDt) {
                return new WP_Error(
                    'amelia_invalid_event',
                    __('Valid periodStart and periodEnd (YYYY-MM-DD HH:mm with periodStart < periodEnd) are required.', 'ameliabooking'),
                    array('status' => 400)
                );
            }

            $firstPeriod['periodStart'] = $startDt->format('Y-m-d H:i:s');
            $firstPeriod['periodEnd']   = $endDt->format('Y-m-d H:i:s');
            $periods[0]                 = $firstPeriod;
            $payload['periods']         = $periods;

            if (array_key_exists('periodStart', $input)) {
                $updatedFields[] = 'periodStart';
            }
            if (array_key_exists('periodEnd', $input)) {
                $updatedFields[] = 'periodEnd';
            }
        }

        if (array_key_exists('price', $input)) {
            if (!is_numeric($input['price']) || (float) $input['price'] < 0.0) {
                return new WP_Error(
                    'amelia_invalid_event',
                    __('price must be a non-negative number.', 'ameliabooking'),
                    array('status' => 400)
                );
            }
            $payload['price'] = (float) $input['price'];
            $updatedFields[]  = 'price';
        }

        if (array_key_exists('maxCapacity', $input)) {
            $maxCap = McpDataHelper::toInt($input['maxCapacity']);
            if ($maxCap < 1) {
                return new WP_Error(
                    'amelia_invalid_event',
                    __('maxCapacity must be at least 1.', 'ameliabooking'),
                    array('status' => 400)
                );
            }
            $payload['maxCapacity'] = $maxCap;
            $updatedFields[]        = 'maxCapacity';
        }

        if (array_key_exists('description', $input)) {
            $desc                   = sanitize_textarea_field(McpDataHelper::toString($input['description']));
            $payload['description'] = $desc !== '' ? $desc : null;
            $updatedFields[]        = 'description';
        }

        if (array_key_exists('color', $input)) {
            $color = sanitize_text_field(trim(McpDataHelper::toString($input['color'])));
            if ($color !== '') {
                $payload['color'] = $color;
                $updatedFields[]  = 'color';
            }
        }

        if (array_key_exists('show', $input)) {
            if (!McpPermissions::isStarterAvailable()) {
                return new WP_Error(
                    'amelia_feature_unavailable',
                    __('Event frontend visibility toggles are not available in your current Amelia plan.', 'ameliabooking'),
                    array('status' => 403)
                );
            }
            $payload['show'] = McpDataHelper::toBool($input['show'], true);
            $updatedFields[] = 'show';
        }

        if (array_key_exists('providerIds', $input)) {
            $providerIds          = McpDataHelper::toPositiveIntList($input['providerIds']);
            $payload['providers'] = array_map(static function (int $id): array {
                return array('id' => $id);
            }, $providerIds);
            $updatedFields[]      = 'providerIds';
        }

        if (array_key_exists('locationId', $input)) {
            $locId                 = McpDataHelper::toInt($input['locationId'], -1);
            $payload['locationId'] = $locId > 0 ? $locId : null;
            $updatedFields[]       = 'locationId';
        }

        if (array_key_exists('depositPayment', $input)) {
            $dp = McpDataHelper::toString($input['depositPayment']);
            if (!in_array($dp, array('disabled', 'fixed', 'percentage'), true)) {
                return new WP_Error(
                    'amelia_invalid_event',
                    __('depositPayment must be "disabled", "fixed", or "percentage".', 'ameliabooking'),
                    array('status' => 400)
                );
            }
            $payload['depositPayment'] = $dp;
            $updatedFields[]           = 'depositPayment';
        }

        if (array_key_exists('deposit', $input)) {
            if (!is_numeric($input['deposit']) || (float) $input['deposit'] < 0.0) {
                return new WP_Error(
                    'amelia_invalid_event',
                    __('deposit must be a non-negative number.', 'ameliabooking'),
                    array('status' => 400)
                );
            }
            $payload['deposit'] = (float) $input['deposit'];
            $updatedFields[]    = 'deposit';
        }

        if (!empty($input['applyGlobally']) && !McpPermissions::isRecurringEventsAvailable()) {
            return new WP_Error(
                'amelia_feature_unavailable',
                __('Recurring events are not available or enabled in your current Amelia plan.', 'ameliabooking'),
                array('status' => 403)
            );
        }

        if ($updatedFields === array()) {
            return new WP_Error(
                'amelia_invalid_event',
                __('Provide at least one field to update on the event.', 'ameliabooking'),
                array('status' => 400)
            );
        }

        $payload['applyGlobally']      = array_key_exists('applyGlobally', $input)
            ? McpDataHelper::toBool($input['applyGlobally'])
            : false;
        $payload['notifyParticipants'] = array_key_exists('notifyParticipants', $input) && McpDataHelper::toBool($input['notifyParticipants'])
            ? 1
            : 0;

        return array(
            'payload'       => $payload,
            'updatedFields' => $updatedFields,
        );
    }
}
