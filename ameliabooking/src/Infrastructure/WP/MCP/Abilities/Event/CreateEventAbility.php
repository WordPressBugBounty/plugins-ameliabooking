<?php

/**
 * @copyright © Melograno Ventures. All rights reserved.
 * @licence   See LICENCE.md for license details.
 */

declare(strict_types=1);

namespace AmeliaBooking\Infrastructure\WP\MCP\Abilities\Event;

use AmeliaBooking\Application\Controller\Booking\Event\AddEventController;
use AmeliaBooking\Infrastructure\WP\MCP\Abilities\AbstractAmeliaAbility;
use AmeliaBooking\Infrastructure\WP\MCP\Support\McpApplicationInvoker;
use AmeliaBooking\Infrastructure\WP\MCP\Support\McpDataHelper;
use AmeliaBooking\Infrastructure\WP\MCP\Support\McpPermissions;
use WP_Error;

class CreateEventAbility extends AbstractAmeliaAbility
{
    public function getName(): string
    {
        return 'amelia/create-event';
    }

    protected function getLabel(): string
    {
        return __('Create Event', 'ameliabooking');
    }

    protected function getDescription(): string
    {
        return __(
            'Use when the user wants to create, add, or set up a new event, class, or group session.' .
            ' Supports single or multiple dates, custom booking open/close times, custom address, capacity/guest options,' .
            ' assigned staff, deposits, and recurring series (based on active licence).' .
            ' ALWAYS confirm name, date-time(s), price, and capacity with the user before calling this ability.',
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
        $properties = array(
            'name'              => array(
                'type'        => 'string',
                'description' => 'The name of the event (required). Confirm with the user before submitting.',
            ),
            'periodStart'       => array(
                'type'        => 'string',
                'description' => 'Primary event start date/time in YYYY-MM-DD HH:mm format (required unless periods is provided).',
            ),
            'periodEnd'         => array(
                'type'        => 'string',
                'description' => 'Primary event end date/time in YYYY-MM-DD HH:mm format (required unless periods is provided).',
            ),
            'periods'           => array(
                'type'        => 'array',
                'minItems'    => 1,
                'description' => 'Optional list of date/time periods for multi-day or multi-session events (takes precedence over periodStart/periodEnd).',
                'items'       => array(
                    'type'                 => 'object',
                    'properties'           => array(
                        'periodStart' => array(
                            'type'        => 'string',
                            'description' => 'Period start date/time in YYYY-MM-DD HH:mm format.',
                        ),
                        'periodEnd'   => array(
                            'type'        => 'string',
                            'description' => 'Period end date/time in YYYY-MM-DD HH:mm format (must be after periodStart).',
                        ),
                    ),
                    'required'             => array('periodStart', 'periodEnd'),
                    'additionalProperties' => false,
                ),
            ),
            'bookingOpens'      => array(
                'type'        => 'string',
                'description' => 'Optional date/time when booking opens in YYYY-MM-DD HH:mm format (omit to open booking immediately).',
            ),
            'bookingCloses'     => array(
                'type'        => 'string',
                'description' => 'Optional date/time when booking closes in YYYY-MM-DD HH:mm format (omit to close when the event starts).',
            ),
            'price'             => array('type' => 'number', 'minimum' => 0, 'description' => 'Price of the event. Default: 0'),
            'maxCapacity'       => array(
                'type'        => 'integer',
                'minimum'     => 1,
                'description' => 'Maximum capacity. Default: 10',
            ),
            'bringingAnyone'    => array(
                'type'        => 'boolean',
                'description' => 'Whether attendees can bring extra guests. Default: true',
            ),
            'bookMultipleTimes' => array(
                'type'        => 'boolean',
                'description' => 'Whether the same customer can book the event more than once. Default: true',
            ),
            'maxExtraPeople'    => array(
                'type'        => 'integer',
                'minimum'     => 0,
                'description' => 'Optional maximum number of extra guests a single attendee can add.',
            ),
            'color'             => array(
                'type'        => 'string',
                'description' => 'Event color as a hex value (e.g. "#1a84ee"). Default: #1a84ee',
            ),
            'customLocation'    => array(
                'type'        => 'string',
                'description' => 'Optional free-text address or venue name (works on all plans when locationId is not used).',
            ),
        );

        if (McpPermissions::isStarterAvailable()) {
            $properties['show'] = array(
                'type'        => 'boolean',
                'description' => 'Whether to show the event on the website. Default: true',
            );
        }

        if (McpPermissions::isDepositAvailable()) {
            $properties['depositPayment'] = array(
                'type'        => 'string',
                'enum'        => array('disabled', 'fixed', 'percentage'),
                'description' => 'Deposit payment type. Default: disabled',
            );
            $properties['deposit']        = array(
                'type'        => 'number',
                'minimum'     => 0,
                'description' => 'Deposit amount (used when depositPayment is fixed or percentage). Default: 0',
            );
        }

        $properties['description'] = array(
            'type'        => 'string',
            'description' => 'Optional public event description.',
        );

        $isAuthenticatedProvider = get_current_user_id() > 0 && McpPermissions::isProvider();
        if (McpPermissions::isMultipleEmployeesAvailable() && !$isAuthenticatedProvider) {
            $properties['providerIds'] = array(
                'type'        => 'array',
                'items'       => array('type' => 'integer', 'minimum' => 1),
                'description' => 'Optional list of assigned employee/provider IDs. Use amelia/list-employees to find IDs.',
            );
        }

        if (McpPermissions::isLocationsAvailable()) {
            $properties['locationId'] = array(
                'type'        => 'integer',
                'minimum'     => 1,
                'description' => 'Optional location ID. Use amelia/list-locations to find IDs.',
            );
        }

        if (McpPermissions::isRecurringEventsAvailable()) {
            $properties['recurring'] = array(
                'type'                 => 'object',
                'description'          => 'Optional recurring schedule to create a series of events.',
                'properties'           => array(
                    'cycle'         => array(
                        'type'        => 'string',
                        'enum'        => array('daily', 'weekly', 'monthly', 'yearly'),
                        'description' => 'Recurrence frequency.',
                    ),
                    'until'         => array(
                        'type'        => 'string',
                        'description' => 'End date for the recurring series in YYYY-MM-DD (or YYYY-MM-DD HH:mm) format.',
                    ),
                    'cycleInterval' => array(
                        'type'        => 'integer',
                        'minimum'     => 1,
                        'description' => 'Repeat every N cycles (e.g. 2 for every 2 weeks). Default: 1',
                    ),
                ),
                'required'             => array('cycle', 'until'),
                'additionalProperties' => false,
            );
        }

        return array(
            'type'                 => 'object',
            'properties'           => $properties,
            'required'             => array('name'),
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
                'events' => array(
                    'type'        => 'array',
                    'description' => 'The created event(s). Multiple items when a recurring series is created.',
                    'items'       => array(
                        'type'       => 'object',
                        'properties' => array(
                            'id'          => array('type' => 'integer', 'description' => 'Event ID'),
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
                                        'periodStart' => array('type' => 'string', 'description' => 'YYYY-MM-DD HH:mm:ss'),
                                        'periodEnd'   => array('type' => 'string', 'description' => 'YYYY-MM-DD HH:mm:ss'),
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
        $payload = self::buildEventPayload($input);
        if ($payload instanceof WP_Error) {
            return $payload;
        }

        $data = McpApplicationInvoker::invoke(
            AddEventController::class,
            $payload
        );

        if ($data instanceof WP_Error) {
            return $data;
        }

        $data = is_array($data) ? $data : array();

        return array(
            'events' => self::projectCreatedEvents(isset($data['events']) ? $data['events'] : array()),
        );
    }

    public function checkPermission(): bool
    {
        return McpPermissions::canWriteEvents();
    }

    /**
     * Validate and build the AddEventController payload from MCP input.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>|WP_Error
     */
    public static function buildEventPayload(array $input)
    {
        $name = isset($input['name']) ? sanitize_text_field(McpDataHelper::toString($input['name'])) : '';
        if ($name === '') {
            return new WP_Error(
                'amelia_invalid_event',
                __('Event name is required.', 'ameliabooking'),
                array('status' => 400)
            );
        }

        $tz      = wp_timezone();
        $periods = self::parsePeriods($input, $tz);
        if ($periods instanceof WP_Error) {
            return $periods;
        }

        $bookingOpens = null;
        $opensDt      = null;
        if (isset($input['bookingOpens']) && trim(McpDataHelper::toString($input['bookingOpens'])) !== '') {
            $rawOpens = sanitize_text_field(trim(McpDataHelper::toString($input['bookingOpens'])));
            $opensDt  = self::parseEventDateTime($rawOpens, $tz);
            if ($opensDt === null) {
                return new WP_Error(
                    'amelia_invalid_event',
                    __('bookingOpens must be a valid date/time in YYYY-MM-DD HH:mm format.', 'ameliabooking'),
                    array('status' => 400)
                );
            }
            $bookingOpens = $opensDt->format('Y-m-d H:i');
        }

        $bookingCloses = null;
        $closesDt      = null;
        if (isset($input['bookingCloses']) && trim(McpDataHelper::toString($input['bookingCloses'])) !== '') {
            $rawCloses = sanitize_text_field(trim(McpDataHelper::toString($input['bookingCloses'])));
            $closesDt  = self::parseEventDateTime($rawCloses, $tz);
            if ($closesDt === null) {
                return new WP_Error(
                    'amelia_invalid_event',
                    __('bookingCloses must be a valid date/time in YYYY-MM-DD HH:mm format.', 'ameliabooking'),
                    array('status' => 400)
                );
            }
            $bookingCloses = $closesDt->format('Y-m-d H:i');
        }

        if ($opensDt !== null && $closesDt !== null && $opensDt >= $closesDt) {
            return new WP_Error(
                'amelia_invalid_event',
                __('bookingCloses must be after bookingOpens.', 'ameliabooking'),
                array('status' => 400)
            );
        }

        if (array_key_exists('show', $input) && !McpDataHelper::toBool($input['show'], true) && !McpPermissions::isStarterAvailable()) {
            return new WP_Error(
                'amelia_feature_unavailable',
                __('Event frontend visibility toggles are not available in your current Amelia plan.', 'ameliabooking'),
                array('status' => 403)
            );
        }

        $color = isset($input['color']) ? sanitize_text_field(McpDataHelper::toString($input['color'])) : '';
        if ($color === '') {
            $color = '#1a84ee';
        }

        $rawDepositPayment = isset($input['depositPayment']) ? McpDataHelper::toString($input['depositPayment']) : '';
        $depositAmount     = isset($input['deposit']) ? max(0.0, McpDataHelper::toFloat($input['deposit'])) : 0.0;
        if (
            (($rawDepositPayment !== '' && $rawDepositPayment !== 'disabled') || $depositAmount > 0.0)
            && !McpPermissions::isDepositAvailable()
        ) {
            return new WP_Error(
                'amelia_feature_unavailable',
                __('Deposit payments are not available or enabled in your current Amelia setup.', 'ameliabooking'),
                array('status' => 403)
            );
        }

        $depositPayment = in_array($rawDepositPayment, array('disabled', 'fixed', 'percentage'), true)
            ? $rawDepositPayment
            : 'disabled';

        $description    = isset($input['description'])
            ? sanitize_textarea_field(McpDataHelper::toString($input['description']))
            : null;
        $customLocation = isset($input['customLocation'])
            ? sanitize_text_field(trim(McpDataHelper::toString($input['customLocation'])))
            : '';

        $locationId = isset($input['locationId']) ? McpDataHelper::toNullableId($input['locationId']) : null;
        if ($locationId !== null && !McpPermissions::isLocationsAvailable()) {
            return new WP_Error(
                'amelia_feature_unavailable',
                __('Locations are not available in your current Amelia plan.', 'ameliabooking'),
                array('status' => 403)
            );
        }

        $providers = null;
        if (array_key_exists('providerIds', $input) && is_array($input['providerIds']) && !empty($input['providerIds'])) {
            if (get_current_user_id() > 0 && McpPermissions::isProvider()) {
                return new WP_Error(
                    'amelia_forbidden',
                    __('Employees cannot assign other providers when creating an event.', 'ameliabooking'),
                    array('status' => 403)
                );
            }
            if (!McpPermissions::isMultipleEmployeesAvailable()) {
                return new WP_Error(
                    'amelia_feature_unavailable',
                    __('Assigning multiple employees is not available in your current Amelia plan.', 'ameliabooking'),
                    array('status' => 403)
                );
            }
            $providers = array();
            $seenIds   = array();
            foreach ($input['providerIds'] as $rawPid) {
                $pid = McpDataHelper::toInt($rawPid);
                if ($pid > 0 && !isset($seenIds[$pid])) {
                    $seenIds[$pid] = true;
                    $providers[]   = array('id' => $pid);
                }
            }
        }

        $recurring = null;
        if (isset($input['recurring']) && is_array($input['recurring'])) {
            if (!McpPermissions::isRecurringEventsAvailable()) {
                return new WP_Error(
                    'amelia_feature_unavailable',
                    __('Recurring events are not available or enabled in your current Amelia plan.', 'ameliabooking'),
                    array('status' => 403)
                );
            }

            $cycle = isset($input['recurring']['cycle'])
                ? strtolower(trim(McpDataHelper::toString($input['recurring']['cycle'])))
                : '';
            if (!in_array($cycle, array('daily', 'weekly', 'monthly', 'yearly'), true)) {
                return new WP_Error(
                    'amelia_invalid_event',
                    __('recurring.cycle must be "daily", "weekly", "monthly", or "yearly".', 'ameliabooking'),
                    array('status' => 400)
                );
            }

            $rawUntil  = isset($input['recurring']['until'])
                ? sanitize_text_field(trim(McpDataHelper::toString($input['recurring']['until'])))
                : '';
            $untilDt   = McpDataHelper::parseDateTime($rawUntil, 'Y-m-d', $tz);
            $untilObj  = null;
            $untilStr  = null;
            if ($untilDt !== null) {
                $untilObj = $untilDt->setTime(23, 59, 59);
                $untilStr = $untilObj->format('Y-m-d H:i:s');
            } else {
                $untilFull = self::parseEventDateTime($rawUntil, $tz);
                if ($untilFull !== null) {
                    $untilObj = $untilFull;
                    $untilStr = $untilFull->format('Y-m-d H:i:s');
                }
            }

            if ($untilStr === null || $untilObj === null) {
                return new WP_Error(
                    'amelia_invalid_event',
                    __('recurring.until must be a valid date in YYYY-MM-DD (or YYYY-MM-DD HH:mm) format.', 'ameliabooking'),
                    array('status' => 400)
                );
            }

            $firstPeriodStart = self::parseEventDateTime($periods[0]['periodStart'], $tz);
            if ($firstPeriodStart !== null && $untilObj < $firstPeriodStart) {
                return new WP_Error(
                    'amelia_invalid_event',
                    __('recurring.until must be on or after the first event period start.', 'ameliabooking'),
                    array('status' => 400)
                );
            }

            $cycleInterval = isset($input['recurring']['cycleInterval'])
                ? max(1, McpDataHelper::toInt($input['recurring']['cycleInterval'], 1))
                : 1;

            $recurring = array(
                'cycle'         => $cycle,
                'until'         => $untilStr,
                'cycleInterval' => $cycleInterval,
            );
        }

        $payload = array(
            'name'              => $name,
            'description'       => $description !== '' ? $description : null,
            'locationId'        => $locationId,
            'customLocation'    => $customLocation !== '' ? $customLocation : null,
            'price'             => isset($input['price']) ? max(0.0, McpDataHelper::toFloat($input['price'])) : 0.0,
            'maxCapacity'       => isset($input['maxCapacity']) ? max(1, McpDataHelper::toInt($input['maxCapacity'], 10)) : 10,
            'bringingAnyone'    => isset($input['bringingAnyone']) ? McpDataHelper::toBool($input['bringingAnyone'], true) : true,
            'bookMultipleTimes' => isset($input['bookMultipleTimes']) ? McpDataHelper::toBool($input['bookMultipleTimes'], true) : true,
            'color'             => $color,
            'show'              => isset($input['show']) ? McpDataHelper::toBool($input['show'], true) : true,
            'depositPayment'    => $depositPayment,
            'deposit'           => $depositAmount,
            'bookingOpens'      => $bookingOpens,
            'bookingCloses'     => $bookingCloses,
            'periods'           => $periods,
        );

        if (array_key_exists('maxExtraPeople', $input) && $input['maxExtraPeople'] !== null) {
            $payload['maxExtraPeople'] = max(0, McpDataHelper::toInt($input['maxExtraPeople']));
        }

        if ($providers !== null) {
            $payload['providers'] = $providers;
        }

        if ($recurring !== null) {
            $payload['recurring'] = $recurring;
        }

        return $payload;
    }

    /**
     * @param array<string, mixed> $input
     * @param \DateTimeZone        $tz
     * @return array<int, array{periodStart: string, periodEnd: string}>|WP_Error
     */
    private static function parsePeriods(array $input, \DateTimeZone $tz)
    {
        $rawPeriods = array();
        if (isset($input['periods']) && is_array($input['periods']) && !empty($input['periods'])) {
            $rawPeriods = $input['periods'];
        } elseif (isset($input['periodStart']) || isset($input['periodEnd'])) {
            $rawPeriods = array(
                array(
                    'periodStart' => isset($input['periodStart']) ? $input['periodStart'] : '',
                    'periodEnd'   => isset($input['periodEnd']) ? $input['periodEnd'] : '',
                ),
            );
        }

        if (empty($rawPeriods)) {
            return new WP_Error(
                'amelia_invalid_event',
                __('Valid periodStart and periodEnd (or non-empty periods array) in YYYY-MM-DD HH:mm format are required.', 'ameliabooking'),
                array('status' => 400)
            );
        }

        $normalized = array();
        foreach ($rawPeriods as $item) {
            if (!is_array($item)) {
                return new WP_Error(
                    'amelia_invalid_event',
                    __('Each period must be an object with periodStart and periodEnd.', 'ameliabooking'),
                    array('status' => 400)
                );
            }

            $periodStart = isset($item['periodStart']) ? sanitize_text_field(trim(McpDataHelper::toString($item['periodStart']))) : '';
            $periodEnd   = isset($item['periodEnd']) ? sanitize_text_field(trim(McpDataHelper::toString($item['periodEnd']))) : '';

            $startDt = self::parseEventDateTime($periodStart, $tz);
            $endDt   = self::parseEventDateTime($periodEnd, $tz);

            if ($startDt === null || $endDt === null || $startDt >= $endDt) {
                return new WP_Error(
                    'amelia_invalid_event',
                    __('Valid name, periodStart, and periodEnd (YYYY-MM-DD HH:mm with periodStart < periodEnd) are required.', 'ameliabooking'),
                    array('status' => 400)
                );
            }

            $normalized[] = array(
                'periodStart' => $startDt->format('Y-m-d H:i'),
                'periodEnd'   => $endDt->format('Y-m-d H:i'),
            );
        }

        return $normalized;
    }

    private static function parseEventDateTime(string $value, \DateTimeZone $tz): ?\DateTimeImmutable
    {
        return McpDataHelper::parseDateTime($value, 'Y-m-d H:i', $tz)
            ?: McpDataHelper::parseDateTime($value, 'Y-m-d H:i:s', $tz);
    }

    /**
     * @param mixed $events
     * @return array<int, array<string, mixed>>
     */
    public static function projectCreatedEvents($events): array
    {
        if (!is_array($events)) {
            return array();
        }

        $result = array();
        foreach ($events as $event) {
            if (!is_array($event)) {
                continue;
            }
            $periods = array();
            if (isset($event['periods']) && is_array($event['periods'])) {
                foreach ($event['periods'] as $period) {
                    if (!is_array($period)) {
                        continue;
                    }
                    $periods[] = array(
                        'periodStart' => isset($period['periodStart']) ? McpDataHelper::toString($period['periodStart']) : '',
                        'periodEnd'   => isset($period['periodEnd']) ? McpDataHelper::toString($period['periodEnd']) : '',
                    );
                }
            }
            $result[] = array(
                'id'          => isset($event['id']) ? McpDataHelper::toInt($event['id']) : 0,
                'name'        => isset($event['name']) ? McpDataHelper::toString($event['name']) : '',
                'price'       => isset($event['price']) ? McpDataHelper::toFloat($event['price']) : 0.0,
                'maxCapacity' => isset($event['maxCapacity']) ? McpDataHelper::toInt($event['maxCapacity']) : 0,
                'color'       => isset($event['color']) ? McpDataHelper::toString($event['color']) : null,
                'show'        => isset($event['show']) ? McpDataHelper::toBool($event['show']) : true,
                'status'      => isset($event['status']) ? McpDataHelper::toString($event['status']) : '',
                'periods'     => $periods,
            );
        }

        return $result;
    }
}
