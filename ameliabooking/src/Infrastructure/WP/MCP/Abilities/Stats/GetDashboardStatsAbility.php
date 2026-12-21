<?php

/**
 * @copyright © Melograno Ventures. All rights reserved.
 * @licence   See LICENCE.md for license details.
 */

declare(strict_types=1);

namespace AmeliaBooking\Infrastructure\WP\MCP\Abilities\Stats;

use AmeliaBooking\Application\Controller\Stats\GetStatsController;
use AmeliaBooking\Infrastructure\WP\MCP\Abilities\AbstractAmeliaAbility;
use AmeliaBooking\Infrastructure\WP\MCP\Resources\DashboardStatsAppResource;
use AmeliaBooking\Infrastructure\WP\MCP\Support\McpApplicationInvoker;
use AmeliaBooking\Infrastructure\WP\MCP\Support\McpDataHelper;
use AmeliaBooking\Infrastructure\WP\MCP\Support\McpPermissions;
use DateTimeImmutable;
use WP_Error;

class GetDashboardStatsAbility extends AbstractAmeliaAbility
{
    private const MAX_RANGE_DAYS = 90;

    public function getName(): string
    {
        return 'amelia/get-dashboard-stats';
    }

    protected function getLabel(): string
    {
        return __('Get Dashboard Stats', 'ameliabooking');
    }

    protected function getDescription(): string
    {
        return __(
            'Use when the user asks for a business performance overview, revenue summary, occupancy rate,' .
            ' new vs returning customers, or top-performing services, employees, and events for a date range.' .
            ' Defaults to the last 7 days and compares against the immediately preceding period of equal length.',
            'ameliabooking'
        );
    }

    protected function getCategory(): string
    {
        return self::CATEGORY_READ;
    }

    protected function isReadOnly(): bool
    {
        return true;
    }

    protected function isIdempotent(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    protected function getMcpMeta(): array
    {
        return DashboardStatsAppResource::toolMeta();
    }

    /**
     * @return array<string, mixed>
     */
    protected function getInputSchema(): array
    {
        $properties = array(
            'startDate'             => array(
                'type'        => 'string',
                'pattern'     => '^\d{4}-\d{2}-\d{2}$',
                'description' => 'Start date in YYYY-MM-DD format (inclusive). Defaults to 6 days ago (7-day window ending today).',
            ),
            'endDate'               => array(
                'type'        => 'string',
                'pattern'     => '^\d{4}-\d{2}-\d{2}$',
                'description' => 'End date in YYYY-MM-DD format (inclusive, max 90-day span). Defaults to today.',
            ),
            'serviceIds'            => array(
                'type'        => 'array',
                'items'       => array('type' => 'integer', 'minimum' => 1),
                'description' => 'Optional service IDs to filter appointment statistics.',
            ),
            'includePreviousPeriod' => array(
                'type'        => 'boolean',
                'description' => 'Include previous-period comparison and deltas. Default: true',
            ),
        );

        if (McpPermissions::isMultipleEmployeesAvailable()) {
            $properties['providerIds'] = array(
                'type'        => 'array',
                'items'       => array('type' => 'integer', 'minimum' => 1),
                'description' => 'Optional employee/provider IDs to filter statistics.',
            );
        }

        if (McpPermissions::isLocationsAvailable()) {
            $properties['locationIds'] = array(
                'type'        => 'array',
                'items'       => array('type' => 'integer', 'minimum' => 1),
                'description' => 'Optional location IDs to filter appointment statistics.',
            );
        }

        $properties['language'] = DashboardStatsAppResource::languageSchemaProperty();

        return array(
            'type'                 => 'object',
            'properties'           => $properties,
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
                'period'                   => array(
                    'type'       => 'object',
                    'properties' => array(
                        'startDate' => array('type' => 'string'),
                        'endDate'   => array('type' => 'string'),
                    ),
                ),
                'currency'                 => array(
                    'type'       => 'object',
                    'properties' => array(
                        'code'      => array('type' => 'string'),
                        'symbol'    => array('type' => 'string'),
                        'position'  => array('type' => 'string'),
                        'decimals'  => array('type' => 'integer'),
                        'separator' => array('type' => 'integer'),
                    ),
                ),
                'summary'                  => array(
                    'type'       => 'object',
                    'properties' => array(
                        'approvedAppointments' => array('type' => 'integer'),
                        'appointmentsRevenue'  => array('type' => 'number'),
                        'eventAttendees'       => array('type' => 'integer'),
                        'eventsRevenue'        => array('type' => 'number'),
                        'packagesRevenue'      => array('type' => 'number'),
                        'totalRevenue'         => array('type' => 'number'),
                        'occupiedMinutes'      => array('type' => 'integer'),
                        'availableMinutes'     => array('type' => 'integer'),
                        'occupancyRatePercent' => array('type' => 'number'),
                    ),
                ),
                'previousPeriodComparison' => array(
                    'type'       => array('object', 'null'),
                    'properties' => array(
                        'approvedAppointments' => array('type' => 'integer'),
                        'appointmentsRevenue'  => array('type' => 'number'),
                        'eventAttendees'       => array('type' => 'integer'),
                        'eventsRevenue'        => array('type' => 'number'),
                        'packagesRevenue'      => array('type' => 'number'),
                        'totalRevenue'         => array('type' => 'number'),
                        'appointmentsDelta'        => array('type' => 'integer'),
                        'revenueDelta'             => array('type' => 'number'),
                        'appointmentsDeltaPercent' => array('type' => array('number', 'null')),
                        'revenueDeltaPercent'      => array('type' => array('number', 'null')),
                    ),
                ),
                'customers'                => array(
                    'type'       => 'object',
                    'properties' => array(
                        'newCustomers'        => array('type' => 'integer'),
                        'returningCustomers'  => array('type' => 'integer'),
                        'pastPeriodCustomers' => array('type' => 'integer'),
                    ),
                ),
                'daily'                    => array(
                    'type'  => 'array',
                    'items' => array(
                        'type'       => 'object',
                        'properties' => array(
                            'date'                 => array('type' => 'string'),
                            'appointments'         => array('type' => 'integer'),
                            'eventAttendees'       => array('type' => 'integer'),
                            'revenue'              => array('type' => 'number'),
                            'occupiedMinutes'      => array('type' => 'integer'),
                            'availableMinutes'     => array('type' => 'integer'),
                            'occupancyRatePercent' => array('type' => 'number'),
                        ),
                    ),
                ),
                'topServices'              => array(
                    'type'  => 'array',
                    'items' => array(
                        'type'       => 'object',
                        'properties' => array(
                            'id'           => array('type' => 'integer'),
                            'name'         => array('type' => 'string'),
                            'appointments' => array('type' => 'integer'),
                            'revenue'      => array('type' => 'number'),
                        ),
                    ),
                ),
                'topEmployees'             => array(
                    'type'  => 'array',
                    'items' => array(
                        'type'       => 'object',
                        'properties' => array(
                            'id'              => array('type' => 'integer'),
                            'name'            => array('type' => 'string'),
                            'appointments'    => array('type' => 'integer'),
                            'revenue'         => array('type' => 'number'),
                            'occupiedMinutes' => array('type' => 'integer'),
                        ),
                    ),
                ),
                'topEvents'                => array(
                    'type'  => 'array',
                    'items' => array(
                        'type'       => 'object',
                        'properties' => array(
                            'id'        => array('type' => 'integer'),
                            'name'      => array('type' => 'string'),
                            'attendees' => array('type' => 'integer'),
                            'revenue'   => array('type' => 'number'),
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
        $query = self::buildStatsQuery($input);
        if ($query instanceof WP_Error) {
            return $query;
        }

        $data = McpApplicationInvoker::invoke(
            GetStatsController::class,
            $query['params'],
            array(),
            'GET'
        );

        if ($data instanceof WP_Error) {
            return $data;
        }

        $data = is_array($data) ? $data : array();

        return self::projectDashboardStats(
            $data,
            $query['startDate'],
            $query['endDate'],
            $query['includePreviousPeriod']
        );
    }

    public function checkPermission(): bool
    {
        return McpPermissions::canReadDashboard();
    }

    /**
     * Validate input filters and build GetStatsController query parameters.
     *
     * @param array<string, mixed> $input
     * @return array{startDate: string, endDate: string, includePreviousPeriod: bool, params: array<string, mixed>}|WP_Error
     */
    public static function buildStatsQuery(array $input)
    {
        $tz    = wp_timezone();
        $today = new DateTimeImmutable('today', $tz);

        $rawStart = isset($input['startDate']) ? sanitize_text_field(trim(McpDataHelper::toString($input['startDate']))) : '';
        $rawEnd   = isset($input['endDate']) ? sanitize_text_field(trim(McpDataHelper::toString($input['endDate']))) : '';

        $startDt = null;
        if ($rawStart !== '') {
            $startDt = McpDataHelper::parseDateTime($rawStart, 'Y-m-d', $tz);
            if ($startDt === null) {
                return new WP_Error(
                    'amelia_invalid_request',
                    __('startDate must be a valid date in YYYY-MM-DD format.', 'ameliabooking'),
                    array('status' => 400)
                );
            }
        }

        $endDt = null;
        if ($rawEnd !== '') {
            $endDt = McpDataHelper::parseDateTime($rawEnd, 'Y-m-d', $tz);
            if ($endDt === null) {
                return new WP_Error(
                    'amelia_invalid_request',
                    __('endDate must be a valid date in YYYY-MM-DD format.', 'ameliabooking'),
                    array('status' => 400)
                );
            }
        }

        if ($startDt === null && $endDt === null) {
            $endDt   = $today;
            $startDt = $today->modify('-6 days');
        } elseif ($startDt === null) {
            $startDt = $endDt->modify('-6 days');
        } elseif ($endDt === null) {
            $endDt = $startDt->modify('+6 days');
        }

        if ($endDt < $startDt) {
            return new WP_Error(
                'amelia_invalid_request',
                __('endDate must be on or after startDate.', 'ameliabooking'),
                array('status' => 400)
            );
        }

        $maxEnd = $startDt->modify('+' . (self::MAX_RANGE_DAYS - 1) . ' days');
        if ($endDt > $maxEnd) {
            $endDt = $maxEnd;
        }

        $startDate = $startDt->format('Y-m-d');
        $endDate   = $endDt->format('Y-m-d');

        $includePreviousPeriod = isset($input['includePreviousPeriod'])
            ? McpDataHelper::toBool($input['includePreviousPeriod'], true)
            : true;

        $params = array(
            'dates' => $startDate . ',' . $endDate,
            'past'  => $includePreviousPeriod ? 1 : 0,
            'stats' => 'appointments,events,customers',
        );

        if (isset($input['serviceIds']) && is_array($input['serviceIds'])) {
            $serviceIds = self::normalizePositiveIds($input['serviceIds']);
            if (!empty($serviceIds)) {
                $params['services'] = implode(',', $serviceIds);
            }
        }

        if (isset($input['providerIds']) && is_array($input['providerIds']) && !empty($input['providerIds'])) {
            if (!McpPermissions::isMultipleEmployeesAvailable()) {
                return new WP_Error(
                    'amelia_feature_unavailable',
                    __('Filtering by multiple employees is not available in your current Amelia plan.', 'ameliabooking'),
                    array('status' => 403)
                );
            }
            $providerIds = self::normalizePositiveIds($input['providerIds']);
            if (!empty($providerIds)) {
                $params['providers'] = implode(',', $providerIds);
            }
        }

        if (isset($input['locationIds']) && is_array($input['locationIds']) && !empty($input['locationIds'])) {
            if (!McpPermissions::isLocationsAvailable()) {
                return new WP_Error(
                    'amelia_feature_unavailable',
                    __('Locations are not available in your current Amelia plan.', 'ameliabooking'),
                    array('status' => 403)
                );
            }
            $locationIds = self::normalizePositiveIds($input['locationIds']);
            if (!empty($locationIds)) {
                $params['locations'] = implode(',', $locationIds);
            }
        }

        return array(
            'startDate'             => $startDate,
            'endDate'               => $endDate,
            'includePreviousPeriod' => $includePreviousPeriod,
            'params'                => $params,
        );
    }

    /**
     * Project raw GetStatsCommandHandler output into a compact, AI-friendly summary.
     *
     * @param array<string, mixed> $raw
     * @return array<string, mixed>
     */
    public static function projectDashboardStats(
        array $raw,
        string $startDate,
        string $endDate,
        bool $includePreviousPeriod = true
    ): array {
        $entities        = isset($raw['entities']) && is_array($raw['entities']) ? $raw['entities'] : array();
        $selectedPeriod  = isset($raw['selectedPeriodStats']) && is_array($raw['selectedPeriodStats'])
            ? $raw['selectedPeriodStats']
            : array();
        $previousPeriod  = isset($raw['previousPeriodStats']) && is_array($raw['previousPeriodStats'])
            ? $raw['previousPeriodStats']
            : array();
        $customersStats  = isset($raw['customersStats']) && is_array($raw['customersStats'])
            ? $raw['customersStats']
            : array();

        $current = self::aggregatePeriodStats($selectedPeriod, $entities);

        $availableMinutes = $current['availableMinutes'];
        $occupiedMinutes  = $current['occupiedMinutes'];
        $occupancyRate    = $availableMinutes > 0
            ? round(min(100.0, ($occupiedMinutes / $availableMinutes) * 100.0), 1)
            : 0.0;

        $previousComparison = null;
        if ($includePreviousPeriod) {
            $prev                 = self::aggregatePeriodStats($previousPeriod, $entities);
            $appointmentsDelta    = $current['approvedAppointments'] - $prev['approvedAppointments'];
            $revenueDelta         = round($current['totalRevenue'] - $prev['totalRevenue'], 2);
            $appointmentsDeltaPct = $prev['approvedAppointments'] > 0
                ? round(($appointmentsDelta / $prev['approvedAppointments']) * 100.0, 1)
                : ($current['approvedAppointments'] === 0 ? 0.0 : null);
            $revenueDeltaPct      = $prev['totalRevenue'] > 0.0
                ? round(($revenueDelta / $prev['totalRevenue']) * 100.0, 1)
                : ($current['totalRevenue'] == 0.0 ? 0.0 : null);

            $previousComparison = array(
                'approvedAppointments'     => $prev['approvedAppointments'],
                'appointmentsRevenue'      => $prev['appointmentsRevenue'],
                'eventAttendees'           => $prev['eventAttendees'],
                'eventsRevenue'            => $prev['eventsRevenue'],
                'packagesRevenue'          => $prev['packagesRevenue'],
                'totalRevenue'             => $prev['totalRevenue'],
                'appointmentsDelta'        => $appointmentsDelta,
                'revenueDelta'             => $revenueDelta,
                'appointmentsDeltaPercent' => $appointmentsDeltaPct,
                'revenueDeltaPercent'      => $revenueDeltaPct,
            );
        }

        return array(
            'period'                   => array(
                'startDate' => $startDate,
                'endDate'   => $endDate,
            ),
            'currency'                 => McpDataHelper::getCurrencyConfig(),
            'summary'                  => array(
                'approvedAppointments' => $current['approvedAppointments'],
                'appointmentsRevenue'  => $current['appointmentsRevenue'],
                'eventAttendees'       => $current['eventAttendees'],
                'eventsRevenue'        => $current['eventsRevenue'],
                'packagesRevenue'      => $current['packagesRevenue'],
                'totalRevenue'         => $current['totalRevenue'],
                'occupiedMinutes'      => $occupiedMinutes,
                'availableMinutes'     => $availableMinutes,
                'occupancyRatePercent' => $occupancyRate,
            ),
            'previousPeriodComparison' => $previousComparison,
            'customers'                => array(
                'newCustomers'        => isset($customersStats['newCustomersCount'])
                    ? McpDataHelper::toInt($customersStats['newCustomersCount'])
                    : 0,
                'returningCustomers'  => isset($customersStats['returningCustomersCount'])
                    ? McpDataHelper::toInt($customersStats['returningCustomersCount'])
                    : 0,
                'pastPeriodCustomers' => isset($customersStats['totalPastPeriodCustomers'])
                    ? McpDataHelper::toInt($customersStats['totalPastPeriodCustomers'])
                    : 0,
            ),
            'daily'                    => self::buildDailySeries($selectedPeriod, $startDate, $endDate),
            'topServices'              => array_slice($current['services'], 0, 10),
            'topEmployees'             => array_slice($current['employees'], 0, 10),
            'topEvents'                => array_slice($current['events'], 0, 10),
        );
    }

    /**
     * @param array<string, mixed> $periodStats
     * @param array<string, mixed> $entities
     * @return array{
     *     approvedAppointments: int,
     *     appointmentsRevenue: float,
     *     eventAttendees: int,
     *     eventsRevenue: float,
     *     packagesRevenue: float,
     *     totalRevenue: float,
     *     occupiedMinutes: int,
     *     availableMinutes: int,
     *     services: array<int, array{id: int, name: string, appointments: int, revenue: float}>,
     *     employees: array<int, array{id: int, name: string, appointments: int, revenue: float, occupiedMinutes: int}>,
     *     events: array<int, array{id: int, name: string, attendees: int, revenue: float}>
     * }
     */
    private static function aggregatePeriodStats(array $periodStats, array $entities): array
    {
        $approvedAppointments = 0;
        $appointmentsRevenue  = 0.0;
        $eventAttendees       = 0;
        $eventsRevenue        = 0.0;
        $packagesRevenue      = 0.0;
        // StatsService reports provider 'occupied' time in minutes and schedule 'intervals' in seconds.
        $occupiedMinutes      = 0;
        $availableSeconds     = 0;

        $serviceTotals  = array();
        $employeeTotals = array();
        $eventTotals    = array();

        $serviceNames  = isset($entities['services']) && is_array($entities['services']) ? $entities['services'] : array();
        $providerNames = isset($entities['providers']) && is_array($entities['providers']) ? $entities['providers'] : array();
        $eventNames    = isset($entities['events']) && is_array($entities['events']) ? $entities['events'] : array();

        foreach ($periodStats as $dayData) {
            if (!is_array($dayData)) {
                continue;
            }

            if (isset($dayData['providers']) && is_array($dayData['providers'])) {
                foreach ($dayData['providers'] as $pid => $provData) {
                    if (!is_array($provData)) {
                        continue;
                    }
                    $id       = (int) $pid;
                    $count    = isset($provData['count']) ? McpDataHelper::toInt($provData['count']) : 0;
                    $rev      = isset($provData['revenue']) ? McpDataHelper::toFloat($provData['revenue']) : 0.0;
                    $occupied = isset($provData['occupied']) ? McpDataHelper::toInt($provData['occupied']) : 0;

                    $approvedAppointments += $count;
                    $appointmentsRevenue  += $rev;
                    $occupiedMinutes      += $occupied;

                    if (isset($provData['intervals']) && is_array($provData['intervals'])) {
                        foreach ($provData['intervals'] as $interval) {
                            if (
                                is_array($interval)
                                && isset($interval['time'])
                                && is_array($interval['time'])
                                && count($interval['time']) >= 2
                            ) {
                                $span = McpDataHelper::toInt($interval['time'][1]) - McpDataHelper::toInt($interval['time'][0]);
                                if ($span > 0) {
                                    $availableSeconds += $span;
                                }
                            }
                        }
                    }

                    if ($count > 0 || $rev > 0.0 || $occupied > 0) {
                        if (!isset($employeeTotals[$id])) {
                            $name                = isset($providerNames[$id]['name'])
                                ? McpDataHelper::toString($providerNames[$id]['name'])
                                : 'Employee #' . $id;
                            $employeeTotals[$id] = array(
                                'id'              => $id,
                                'name'            => $name,
                                'appointments'    => 0,
                                'revenue'         => 0.0,
                                'occupiedMinutes' => 0,
                            );
                        }
                        $employeeTotals[$id]['appointments']    += $count;
                        $employeeTotals[$id]['revenue']         += $rev;
                        $employeeTotals[$id]['occupiedMinutes'] += $occupied;
                    }
                }
            }

            if (isset($dayData['services']) && is_array($dayData['services'])) {
                foreach ($dayData['services'] as $sid => $svcData) {
                    if (!is_array($svcData)) {
                        continue;
                    }
                    $id    = (int) $sid;
                    $count = isset($svcData['count']) ? McpDataHelper::toInt($svcData['count']) : 0;
                    $rev   = isset($svcData['revenue']) ? McpDataHelper::toFloat($svcData['revenue']) : 0.0;

                    if ($count > 0 || $rev > 0.0) {
                        if (!isset($serviceTotals[$id])) {
                            $name               = isset($serviceNames[$id]['name'])
                                ? McpDataHelper::toString($serviceNames[$id]['name'])
                                : 'Service #' . $id;
                            $serviceTotals[$id] = array(
                                'id'           => $id,
                                'name'         => $name,
                                'appointments' => 0,
                                'revenue'      => 0.0,
                            );
                        }
                        $serviceTotals[$id]['appointments'] += $count;
                        $serviceTotals[$id]['revenue']      += $rev;
                    }
                }
            }

            $packagesRevenue += self::sumPackageRevenue($dayData);

            if (isset($dayData['events']) && is_array($dayData['events'])) {
                foreach ($dayData['events'] as $eid => $evData) {
                    if (!is_array($evData)) {
                        continue;
                    }
                    $id        = (int) $eid;
                    $attendees = 0;
                    $rev       = 0.0;

                    if (isset($evData['spots']) && is_array($evData['spots'])) {
                        $attendees += isset($evData['spots']['count'])
                            ? McpDataHelper::toInt($evData['spots']['count'])
                            : 0;
                        $rev       += isset($evData['spots']['revenue'])
                            ? McpDataHelper::toFloat($evData['spots']['revenue'])
                            : 0.0;
                    }

                    if (isset($evData['tickets']['items']) && is_array($evData['tickets']['items'])) {
                        foreach ($evData['tickets']['items'] as $ticketData) {
                            if (!is_array($ticketData)) {
                                continue;
                            }
                            $attendees += isset($ticketData['count']) ? McpDataHelper::toInt($ticketData['count']) : 0;
                            $rev       += isset($ticketData['revenue']) ? McpDataHelper::toFloat($ticketData['revenue']) : 0.0;
                        }
                    }

                    $eventAttendees += $attendees;
                    $eventsRevenue  += $rev;

                    if ($attendees > 0 || $rev > 0.0) {
                        if (!isset($eventTotals[$id])) {
                            $name             = isset($eventNames[$id]['name'])
                                ? McpDataHelper::toString($eventNames[$id]['name'])
                                : 'Event #' . $id;
                            $eventTotals[$id] = array(
                                'id'        => $id,
                                'name'      => $name,
                                'attendees' => 0,
                                'revenue'   => 0.0,
                            );
                        }
                        $eventTotals[$id]['attendees'] += $attendees;
                        $eventTotals[$id]['revenue']   += $rev;
                    }
                }
            }
        }

        $services = array();
        foreach ($serviceTotals as $item) {
            $services[] = array(
                'id'           => $item['id'],
                'name'         => $item['name'],
                'appointments' => $item['appointments'],
                'revenue'      => round($item['revenue'], 2),
            );
        }
        usort($services, static function (array $a, array $b): int {
            if ($b['revenue'] !== $a['revenue']) {
                return $b['revenue'] <=> $a['revenue'];
            }
            return $b['appointments'] <=> $a['appointments'];
        });

        $employees = array();
        foreach ($employeeTotals as $item) {
            $employees[] = array(
                'id'              => $item['id'],
                'name'            => $item['name'],
                'appointments'    => $item['appointments'],
                'revenue'         => round($item['revenue'], 2),
                'occupiedMinutes' => $item['occupiedMinutes'],
            );
        }
        usort($employees, static function (array $a, array $b): int {
            if ($b['revenue'] !== $a['revenue']) {
                return $b['revenue'] <=> $a['revenue'];
            }
            return $b['appointments'] <=> $a['appointments'];
        });

        $events = array();
        foreach ($eventTotals as $item) {
            $events[] = array(
                'id'        => $item['id'],
                'name'      => $item['name'],
                'attendees' => $item['attendees'],
                'revenue'   => round($item['revenue'], 2),
            );
        }
        usort($events, static function (array $a, array $b): int {
            if ($b['revenue'] !== $a['revenue']) {
                return $b['revenue'] <=> $a['revenue'];
            }
            return $b['attendees'] <=> $a['attendees'];
        });

        $appointmentsRevenue = round($appointmentsRevenue, 2);
        $eventsRevenue       = round($eventsRevenue, 2);
        $packagesRevenue     = round($packagesRevenue, 2);

        return array(
            'approvedAppointments' => $approvedAppointments,
            'appointmentsRevenue'  => $appointmentsRevenue,
            'eventAttendees'       => $eventAttendees,
            'eventsRevenue'        => $eventsRevenue,
            'packagesRevenue'      => $packagesRevenue,
            // Package purchases are reported apart from provider revenue, as on the admin dashboard.
            'totalRevenue'         => round($appointmentsRevenue + $eventsRevenue + $packagesRevenue, 2),
            'occupiedMinutes'      => $occupiedMinutes,
            'availableMinutes'     => (int) round($availableSeconds / 60),
            'services'             => $services,
            'employees'            => $employees,
            'events'               => $events,
        );
    }

    /**
     * Build a contiguous day-by-day series across [startDate, endDate] for daily revenue/occupancy trend charts.
     *
     * @param array<string, mixed> $periodStats
     * @return array<int, array{
     *     date: string,
     *     appointments: int,
     *     eventAttendees: int,
     *     revenue: float,
     *     occupiedMinutes: int,
     *     availableMinutes: int,
     *     occupancyRatePercent: float
     * }>
     */
    private static function buildDailySeries(array $periodStats, string $startDate, string $endDate): array
    {
        $tz      = wp_timezone();
        $startDt = McpDataHelper::parseDateTime($startDate, 'Y-m-d', $tz);
        $endDt   = McpDataHelper::parseDateTime($endDate, 'Y-m-d', $tz);

        $dates = array();
        if ($startDt !== null && $endDt !== null && $endDt >= $startDt) {
            $cursor = $startDt;
            $guard  = 0;
            while ($cursor <= $endDt && $guard < self::MAX_RANGE_DAYS) {
                $dates[] = $cursor->format('Y-m-d');
                $cursor  = $cursor->modify('+1 day');
                $guard++;
            }
        } else {
            foreach (array_keys($periodStats) as $rawKey) {
                $key = (string) $rawKey;
                if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $key)) {
                    $dates[] = $key;
                }
            }
            sort($dates);
        }

        $series = array();
        foreach ($dates as $dateKey) {
            $dayData = isset($periodStats[$dateKey]) && is_array($periodStats[$dateKey])
                ? $periodStats[$dateKey]
                : array();

            $appts    = 0;
            $apptRev  = 0.0;
            $occMin   = 0;
            $availSec = 0;

            if (isset($dayData['providers']) && is_array($dayData['providers'])) {
                foreach ($dayData['providers'] as $provData) {
                    if (!is_array($provData)) {
                        continue;
                    }
                    $appts   += isset($provData['count']) ? McpDataHelper::toInt($provData['count']) : 0;
                    $apptRev += isset($provData['revenue']) ? McpDataHelper::toFloat($provData['revenue']) : 0.0;
                    $occMin  += isset($provData['occupied']) ? McpDataHelper::toInt($provData['occupied']) : 0;

                    if (isset($provData['intervals']) && is_array($provData['intervals'])) {
                        foreach ($provData['intervals'] as $interval) {
                            if (
                                is_array($interval)
                                && isset($interval['time'])
                                && is_array($interval['time'])
                                && count($interval['time']) >= 2
                            ) {
                                $span = McpDataHelper::toInt($interval['time'][1]) - McpDataHelper::toInt($interval['time'][0]);
                                if ($span > 0) {
                                    $availSec += $span;
                                }
                            }
                        }
                    }
                }
            }

            $attendees = 0;
            $eventRev  = 0.0;
            if (isset($dayData['events']) && is_array($dayData['events'])) {
                foreach ($dayData['events'] as $evData) {
                    if (!is_array($evData)) {
                        continue;
                    }
                    if (isset($evData['spots']) && is_array($evData['spots'])) {
                        $attendees += isset($evData['spots']['count']) ? McpDataHelper::toInt($evData['spots']['count']) : 0;
                        $eventRev  += isset($evData['spots']['revenue']) ? McpDataHelper::toFloat($evData['spots']['revenue']) : 0.0;
                    }
                    if (isset($evData['tickets']['items']) && is_array($evData['tickets']['items'])) {
                        foreach ($evData['tickets']['items'] as $ticketData) {
                            if (!is_array($ticketData)) {
                                continue;
                            }
                            $attendees += isset($ticketData['count']) ? McpDataHelper::toInt($ticketData['count']) : 0;
                            $eventRev  += isset($ticketData['revenue']) ? McpDataHelper::toFloat($ticketData['revenue']) : 0.0;
                        }
                    }
                }
            }

            $availMin = (int) round($availSec / 60);
            $occPct   = $availMin > 0 ? round(min(100.0, ($occMin / $availMin) * 100.0), 1) : 0.0;

            $series[] = array(
                'date'                 => $dateKey,
                'appointments'         => $appts,
                'eventAttendees'       => $attendees,
                'revenue'              => round($apptRev + $eventRev + self::sumPackageRevenue($dayData), 2),
                'occupiedMinutes'      => $occMin,
                'availableMinutes'     => $availMin,
                'occupancyRatePercent' => $occPct,
            );
        }

        return $series;
    }

    /**
     * Package purchase revenue for one day of StatsService data (packages[*].revenue).
     *
     * @param array<string, mixed> $dayData
     */
    private static function sumPackageRevenue(array $dayData): float
    {
        $revenue = 0.0;
        if (isset($dayData['packages']) && is_array($dayData['packages'])) {
            foreach ($dayData['packages'] as $packageData) {
                if (is_array($packageData) && isset($packageData['revenue'])) {
                    $revenue += McpDataHelper::toFloat($packageData['revenue']);
                }
            }
        }

        return $revenue;
    }

    /**
     * @param array<int, mixed> $rawIds
     * @return array<int, int>
     */
    private static function normalizePositiveIds(array $rawIds): array
    {
        $ids = array();
        foreach ($rawIds as $rawId) {
            $id = McpDataHelper::toInt($rawId);
            if ($id > 0) {
                $ids[$id] = $id;
            }
        }

        return array_values($ids);
    }
}
