<?php

/**
 * @copyright © Melograno Ventures. All rights reserved.
 * @licence   See LICENCE.md for license details.
 */

declare(strict_types=1);

namespace AmeliaBooking\Infrastructure\WP\MCP\Abilities\Appointment;

use AmeliaBooking\Application\Controller\Booking\Appointment\GetAppointmentsController;
use AmeliaBooking\Infrastructure\WP\MCP\Abilities\AbstractAmeliaAbility;
use AmeliaBooking\Infrastructure\WP\MCP\Resources\AppointmentsAgendaAppResource;
use AmeliaBooking\Infrastructure\WP\MCP\Support\McpApplicationInvoker;
use AmeliaBooking\Infrastructure\WP\MCP\Support\McpDataHelper;
use AmeliaBooking\Infrastructure\WP\MCP\Support\McpPermissions;
use Throwable;
use WP_Error;

class ListAppointmentsAbility extends AbstractAmeliaAbility
{
    /** @var array<int, string> */
    /**
     * Source pages of LIST_MAX_LIMIT appointments scanned when filtering by payment status (5,000 appointments).
     */
    private const MAX_PAYMENT_SCAN_PAGES = 10;

    public const PAYMENT_STATUS_FILTERS = array(
        'unpaid',
        'pending',
        'partiallyPaid',
        'paid',
        'refunded',
    );

    public function getName(): string
    {
        return 'amelia/list-appointments';
    }

    protected function getLabel(): string
    {
        return __('List Appointments', 'ameliabooking');
    }

    protected function getDescription(): string
    {
        return __(
            'Use when the user asks about existing appointments, upcoming bookings, unpaid appointments, or wants to find' .
            ' a specific appointment to reschedule or cancel. Returns a compact appointment list with IDs, dates,' .
            ' service, provider, customer booking IDs, booking status, and payment summary (paymentStatus, totalAmount,' .
            ' paidAmount, dueAmount). Supports filtering by date range, provider, service, customer, status, and' .
            ' paymentStatus ("unpaid", "pending", "partiallyPaid", "paid", "refunded"). Results are paginated' .
            ' (use page and limit; default 25 per page). When dates are omitted, only appointments from today through' .
            ' the next 90 days are returned. Date ranges longer than 180 days are automatically shortened.' .
            ' A paymentStatus filter inspects up to 5,000 appointments and sets truncated=true when more remain unscanned.',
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
        return AppointmentsAgendaAppResource::toolMeta();
    }

    /**
     * @return array<string, mixed>
     */
    protected function getInputSchema(): array
    {
        return array(
            'type'                 => 'object',
            'default'              => array(),
            'properties'           => array(
                'dates'     => array(
                    'type'        => 'array',
                    'items'       => array('type' => 'string'),
                    'maxItems'    => 2,
                    'description' => 'Optional date range as [startDate, endDate] in YYYY-MM-DD format. ' .
                        'Defaults to today through 90 days ahead. Maximum span is 180 days.',
                ),
                'limit'     => array(
                    'type'        => 'integer',
                    'minimum'     => 1,
                    'maximum'     => 500,
                    'description' => 'Number of appointments per page (default 25, max 500). Use with page for pagination.',
                ),
                'providers' => array(
                    'type'        => 'array',
                    'items'       => array('type' => 'integer'),
                    'description' => 'Filter by provider/employee IDs. Use amelia/list-employees to find IDs.',
                ),
                'services'  => array(
                    'type'        => 'array',
                    'items'       => array('type' => 'integer'),
                    'description' => 'Filter by service IDs. Use amelia/list-services to find IDs.',
                ),
                'customers' => array(
                    'type'        => 'array',
                    'items'       => array('type' => 'integer'),
                    'description' => 'Filter by customer IDs. Use amelia/list-customers to find IDs.',
                ),
                'status'        => array(
                    'type'        => 'string',
                    'enum'        => McpPermissions::isNoShowAvailable()
                        ? array('approved', 'pending', 'canceled', 'rejected', 'no-show')
                        : array('approved', 'pending', 'canceled', 'rejected'),
                    'description' => 'Filter by appointment status.',
                ),
                'paymentStatus' => array(
                    'type'        => 'string',
                    'enum'        => self::PAYMENT_STATUS_FILTERS,
                    'description' => 'Filter by payment status. Use "unpaid" to find active appointments' .
                        ' with remaining balance due (pending or partiallyPaid).',
                ),
                'search'        => array(
                    'type'        => 'string',
                    'description' => 'Free-text search across service, provider, and customer names.',
                ),
                'page'      => array(
                    'type'        => 'integer',
                    'minimum'     => 1,
                    'description' => 'Page number for pagination (default 1).',
                ),
                'language'  => AppointmentsAgendaAppResource::languageSchemaProperty(),
            ),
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
                'appointments'  => array(
                    'type'                 => 'object',
                    'description'          => 'Appointments grouped by date (YYYY-MM-DD). Each key contains { date, appointments[] }.',
                    'additionalProperties' => array(
                        'type'       => 'object',
                        'properties' => array(
                            'date'         => array('type' => 'string', 'description' => 'YYYY-MM-DD'),
                            'appointments' => array(
                                'type'  => 'array',
                                'items' => array(
                                    'type'       => 'object',
                                    'properties' => array(
                                        'id'            => array('type' => 'integer', 'description' => 'Appointment ID'),
                                        'serviceId'     => array('type' => 'integer'),
                                        'serviceName'   => array('type' => array('string', 'null')),
                                        'providerId'    => array('type' => 'integer'),
                                        'providerName'  => array('type' => array('string', 'null')),
                                        'locationId'    => array('type' => array('integer', 'null')),
                                        'bookingStart'  => array('type' => 'string', 'description' => 'YYYY-MM-DD HH:mm:ss'),
                                        'bookingEnd'    => array('type' => 'string', 'description' => 'YYYY-MM-DD HH:mm:ss'),
                                        'status'        => array(
                                            'type'        => 'string',
                                            'description' => '"approved", "pending", "canceled", "rejected", "no-show"',
                                        ),
                                        'internalNotes' => array('type' => array('string', 'null')),
                                        'cancelable'    => array('type' => 'boolean'),
                                        'reschedulable' => array('type' => 'boolean'),
                                        'paymentStatus' => array(
                                            'type'        => 'string',
                                            'description' => '"paid", "partiallyPaid", "pending", or "refunded"',
                                        ),
                                        'totalAmount'   => array('type' => 'number'),
                                        'paidAmount'    => array('type' => 'number'),
                                        'dueAmount'     => array('type' => 'number'),
                                        'bookings'      => array(
                                            'type'  => 'array',
                                            'items' => array(
                                                'type'       => 'object',
                                                'properties' => array(
                                                    'id'            => array(
                                                        'type'        => 'integer',
                                                        'description' => 'CustomerBooking ID — use as bookingId for amelia/cancel-booking',
                                                    ),
                                                    'customerId'    => array('type' => 'integer'),
                                                    'customerName'  => array('type' => array('string', 'null')),
                                                    'bookedById'    => array('type' => array('integer', 'null')),
                                                    'persons'       => array('type' => 'integer'),
                                                    'status'        => array('type' => 'string'),
                                                    'price'         => array('type' => 'number'),
                                                    'paymentStatus' => array('type' => 'string'),
                                                    'totalAmount'   => array('type' => 'number'),
                                                    'paidAmount'    => array('type' => 'number'),
                                                    'dueAmount'     => array('type' => 'number'),
                                                ),
                                            ),
                                        ),
                                    ),
                                ),
                            ),
                        ),
                    ),
                ),
                'filteredCount' => array('type' => 'integer', 'description' => 'Appointments matching the current filters'),
                'totalCount'    => array('type' => 'integer'),
                'totalApproved' => array('type' => 'integer'),
                'totalPending'  => array('type' => 'integer'),
                'truncated'     => array(
                    'type'        => 'boolean',
                    'description' => 'True when payment-status filtering reached the scan budget before checking all matching appointments.',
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
        $pagination = McpDataHelper::getListPaginationParams($input);
        $params     = array_merge(
            array('asArray' => false),
            $pagination
        );

        $paymentFilter = null;
        if (isset($input['paymentStatus']) && McpDataHelper::toString($input['paymentStatus']) !== '') {
            $candidate = sanitize_text_field(trim(McpDataHelper::toString($input['paymentStatus'])));
            if (!in_array($candidate, self::PAYMENT_STATUS_FILTERS, true)) {
                return new WP_Error(
                    'amelia_invalid_request',
                    __('Invalid paymentStatus filter. Allowed values: unpaid, pending, partiallyPaid, paid, refunded.', 'ameliabooking'),
                    array('status' => 400)
                );
            }
            $paymentFilter = $candidate;
        }

        $dates           = !empty($input['dates']) && is_array($input['dates']) ? array_values($input['dates']) : array();
        $params['dates'] = McpDataHelper::clampRange(
            isset($dates[0]) && is_string($dates[0]) ? $dates[0] : null,
            isset($dates[1]) && is_string($dates[1]) ? $dates[1] : null,
            McpDataHelper::DEFAULT_DATE_RANGE_DAYS,
            McpDataHelper::MAX_DATE_RANGE_DAYS,
            false
        );

        if (!empty($input['providers'])) {
            $params['providers'] = array_map('intval', (array) $input['providers']);
        }
        if (!empty($input['services'])) {
            $params['services'] = array_map('intval', (array) $input['services']);
        }
        if (!empty($input['customers'])) {
            $params['customers'] = array_map('intval', (array) $input['customers']);
        }
        $requestedStatus = null;
        if (!empty($input['status'])) {
            $requestedStatus  = sanitize_text_field((string) $input['status']);
            $params['status'] = $requestedStatus;
        }
        if (!empty($input['search'])) {
            $params['search'] = sanitize_text_field((string) $input['search']);
        }

        if ($paymentFilter !== null) {
            $params['page']  = 1;
            $params['limit'] = McpDataHelper::LIST_MAX_LIMIT;
        }

        $data = McpApplicationInvoker::invoke(
            GetAppointmentsController::class,
            $params,
            array(),
            'GET'
        );

        if ($data instanceof WP_Error) {
            return $data;
        }

        $data = is_array($data) ? $data : array();

        $rawAppointments = isset($data['appointments']) && is_array($data['appointments']) ? $data['appointments'] : array();
        $truncated       = false;
        if ($paymentFilter !== null && isset($data['filteredCount'])) {
            // Payment status is not a controller filter, so every source page must be scanned before
            // filtering; otherwise matches past the first pages are silently missed and the count is wrong.
            $sourcePages = (int) ceil((int) $data['filteredCount'] / McpDataHelper::LIST_MAX_LIMIT);
            $lastPage    = min($sourcePages, self::MAX_PAYMENT_SCAN_PAGES);
            $truncated   = $sourcePages > $lastPage;

            for ($sourcePage = 2; $sourcePage <= $lastPage; $sourcePage++) {
                $pageParams         = $params;
                $pageParams['page'] = $sourcePage;
                $pageData           = McpApplicationInvoker::invoke(
                    GetAppointmentsController::class,
                    $pageParams,
                    array(),
                    'GET'
                );
                if ($pageData instanceof WP_Error) {
                    return $pageData;
                }
                if (!is_array($pageData) || !isset($pageData['appointments']) || !is_array($pageData['appointments'])) {
                    continue;
                }
                foreach ($pageData['appointments'] as $dateKey => $group) {
                    if (!is_array($group) || empty($group['appointments']) || !is_array($group['appointments'])) {
                        continue;
                    }
                    if (!isset($rawAppointments[$dateKey]) || !is_array($rawAppointments[$dateKey])) {
                        $rawAppointments[$dateKey] = $group;
                    } else {
                        $existingList                                = isset($rawAppointments[$dateKey]['appointments'])
                            && is_array($rawAppointments[$dateKey]['appointments'])
                            ? $rawAppointments[$dateKey]['appointments']
                            : array();
                        $rawAppointments[$dateKey]['appointments'] = array_merge($existingList, $group['appointments']);
                    }
                }
            }
        }

        $nameMaps  = self::resolveEntityNameMaps($rawAppointments);
        $projected = self::projectAppointments($rawAppointments, $nameMaps);

        if ($paymentFilter !== null) {
            $filteredResult = self::filterProjectedAppointmentsByPayment(
                $projected,
                $paymentFilter,
                $requestedStatus,
                $pagination['page'],
                $pagination['limit']
            );

            return array(
                'appointments'  => $filteredResult['appointments'],
                'filteredCount' => $filteredResult['filteredCount'],
                'totalCount'    => isset($data['totalCount']) ? (int) $data['totalCount'] : 0,
                'totalApproved' => isset($data['totalApproved']) ? (int) $data['totalApproved'] : 0,
                'totalPending'  => isset($data['totalPending']) ? (int) $data['totalPending'] : 0,
                'truncated'     => $truncated,
            );
        }

        return array(
            'appointments'  => $projected,
            'filteredCount' => isset($data['filteredCount']) ? (int) $data['filteredCount'] : 0,
            'totalCount'    => isset($data['totalCount']) ? (int) $data['totalCount'] : 0,
            'totalApproved' => isset($data['totalApproved']) ? (int) $data['totalApproved'] : 0,
            'totalPending'  => isset($data['totalPending']) ? (int) $data['totalPending'] : 0,
            'truncated'     => false,
        );
    }

    public function checkPermission(): bool
    {
        return McpPermissions::canReadAppointments();
    }

    /**
     * @param mixed $grouped
     * @param array{services?: array<int, string>, providers?: array<int, string>, customers?: array<int, string>} $nameMaps
     * @return object
     */
    public static function projectAppointments($grouped, array $nameMaps = array()): object
    {
        $out = array();
        if (!is_array($grouped)) {
            return (object) $out;
        }

        $serviceNames  = isset($nameMaps['services']) ? $nameMaps['services'] : array();
        $providerNames = isset($nameMaps['providers']) ? $nameMaps['providers'] : array();
        $customerNames = isset($nameMaps['customers']) ? $nameMaps['customers'] : array();

        foreach ($grouped as $date => $group) {
            if (!is_array($group)) {
                continue;
            }

            $out[(string) $date] = array(
                'date'         => isset($group['date']) ? (string) $group['date'] : (string) $date,
                'appointments' => McpDataHelper::mapList(
                    isset($group['appointments']) ? $group['appointments'] : array(),
                    function ($appointment) use ($serviceNames, $providerNames, $customerNames) {
                        $serviceId  = isset($appointment['serviceId']) ? (int) $appointment['serviceId'] : 0;
                        $providerId = isset($appointment['providerId']) ? (int) $appointment['providerId'] : 0;

                        $bookings = McpDataHelper::mapList(
                            isset($appointment['bookings']) ? $appointment['bookings'] : array(),
                            function ($booking) use ($customerNames) {
                                $customerId     = isset($booking['customerId']) ? McpDataHelper::toInt($booking['customerId']) : 0;
                                $paymentSummary = self::summarizeBookingPayment($booking);

                                return array(
                                    'id'            => isset($booking['id']) ? McpDataHelper::toInt($booking['id']) : 0,
                                    'customerId'    => $customerId,
                                    'customerName'  => isset($customerNames[$customerId]) ? $customerNames[$customerId] : null,
                                    'bookedById'    => !empty($booking['bookedById']) ? McpDataHelper::toInt($booking['bookedById']) : null,
                                    'persons'       => isset($booking['persons']) ? McpDataHelper::toInt($booking['persons'], 1) : 1,
                                    'status'        => isset($booking['status']) ? McpDataHelper::toString($booking['status']) : '',
                                    'price'         => isset($booking['price']) ? McpDataHelper::toFloat($booking['price']) : 0.0,
                                    'paymentStatus' => $paymentSummary['paymentStatus'],
                                    'totalAmount'   => $paymentSummary['totalAmount'],
                                    'paidAmount'    => $paymentSummary['paidAmount'],
                                    'dueAmount'     => $paymentSummary['dueAmount'],
                                );
                            }
                        );

                        $apptPayment = self::summarizeAppointmentPayment($bookings);

                        return array(
                            'id'            => isset($appointment['id']) ? (int) $appointment['id'] : 0,
                            'serviceId'     => $serviceId,
                            'serviceName'   => isset($serviceNames[$serviceId]) ? $serviceNames[$serviceId] : null,
                            'providerId'    => $providerId,
                            'providerName'  => isset($providerNames[$providerId]) ? $providerNames[$providerId] : null,
                            'locationId'    => !empty($appointment['locationId']) ? (int) $appointment['locationId'] : null,
                            'bookingStart'  => isset($appointment['bookingStart']) ? (string) $appointment['bookingStart'] : '',
                            'bookingEnd'    => isset($appointment['bookingEnd']) ? (string) $appointment['bookingEnd'] : '',
                            'status'        => isset($appointment['status']) ? (string) $appointment['status'] : '',
                            'internalNotes' => !empty($appointment['internalNotes']) ? (string) $appointment['internalNotes'] : null,
                            'cancelable'    => !empty($appointment['cancelable']),
                            'reschedulable' => !empty($appointment['reschedulable']),
                            'paymentStatus' => $apptPayment['paymentStatus'],
                            'totalAmount'   => $apptPayment['totalAmount'],
                            'paidAmount'    => $apptPayment['paidAmount'],
                            'dueAmount'     => $apptPayment['dueAmount'],
                            'bookings'      => $bookings,
                        );
                    }
                ),
            );
        }

        return (object) $out;
    }

    /**
     * Compute payment status, total, paid, and due amounts for a single raw CustomerBooking array.
     *
     * @param array<string, mixed> $booking
     * @return array{paymentStatus: string, totalAmount: float, paidAmount: float, dueAmount: float}
     */
    public static function summarizeBookingPayment(array $booking): array
    {
        $paidFromPayments = 0.0;
        $refundedAmount   = 0.0;
        if (isset($booking['payments']) && is_array($booking['payments'])) {
            foreach ($booking['payments'] as $payment) {
                if (!is_array($payment)) {
                    continue;
                }
                $payStatus = isset($payment['status']) ? McpDataHelper::toString($payment['status']) : '';
                $payAmount = isset($payment['amount']) ? McpDataHelper::toFloat($payment['amount']) : 0.0;
                if ($payStatus === 'paid' || $payStatus === 'partiallyPaid') {
                    $paidFromPayments += $payAmount;
                } elseif ($payStatus === 'refunded') {
                    $refundedAmount += $payAmount;
                }
            }
        }

        if (isset($booking['paymentSummary']) && is_array($booking['paymentSummary'])) {
            $summary    = $booking['paymentSummary'];
            $subtotal   = isset($summary['subtotal']) ? McpDataHelper::toFloat($summary['subtotal']) : 0.0;
            $tax        = isset($summary['tax']) ? McpDataHelper::toFloat($summary['tax']) : 0.0;
            $wcTax      = isset($summary['wcTax']) ? McpDataHelper::toFloat($summary['wcTax']) : 0.0;
            $discount   = isset($summary['discount']) ? McpDataHelper::toFloat($summary['discount']) : 0.0;
            $wcDiscount = isset($summary['wcDiscount']) ? McpDataHelper::toFloat($summary['wcDiscount']) : 0.0;
            $total      = max(0.0, round($subtotal + $tax + $wcTax - $discount - $wcDiscount, 2));
            $paid       = isset($summary['paid'])
                ? max(0.0, round(McpDataHelper::toFloat($summary['paid']), 2))
                : max(0.0, round($paidFromPayments, 2));
        } else {
            $persons    = isset($booking['persons']) ? max(1, McpDataHelper::toInt($booking['persons'], 1)) : 1;
            $basePrice  = isset($booking['price']) ? McpDataHelper::toFloat($booking['price']) : 0.0;
            $aggregated = !array_key_exists('aggregatedPrice', $booking)
                || McpDataHelper::toBool($booking['aggregatedPrice'], true);
            $subtotal   = $basePrice * ($aggregated ? $persons : 1);

            if (isset($booking['extras']) && is_array($booking['extras'])) {
                foreach ($booking['extras'] as $extra) {
                    if (!is_array($extra)) {
                        continue;
                    }
                    $extraPrice = isset($extra['price']) ? McpDataHelper::toFloat($extra['price']) : 0.0;
                    $extraQty   = isset($extra['quantity']) ? max(1, McpDataHelper::toInt($extra['quantity'], 1)) : 1;
                    $extraAgg   = !array_key_exists('aggregatedPrice', $extra)
                        || McpDataHelper::toBool($extra['aggregatedPrice'], true);
                    $subtotal  += $extraPrice * $extraQty * ($extraAgg ? $persons : 1);
                }
            }

            $total = max(0.0, round($subtotal, 2));
            $paid  = max(0.0, round($paidFromPayments, 2));
        }

        $due = max(0.0, round($total - $paid, 2));

        if ($total <= 0.0) {
            $paymentStatus = $refundedAmount > 0.0 ? 'refunded' : 'paid';
        } elseif ($paid >= $total - 0.005) {
            $paymentStatus = 'paid';
        } elseif ($refundedAmount >= $total - 0.005) {
            $paymentStatus = 'refunded';
        } elseif ($paid > 0.0) {
            $paymentStatus = 'partiallyPaid';
        } else {
            $paymentStatus = 'pending';
        }

        if ($paymentStatus === 'refunded') {
            // A refunded booking owes nothing; counting its price as due inflates the appointment's balance.
            $due = 0.0;
        }

        return array(
            'paymentStatus' => $paymentStatus,
            'totalAmount'   => $total,
            'paidAmount'    => $paid,
            'dueAmount'     => $due,
        );
    }

    /**
     * Aggregate projected booking payment summaries onto the parent appointment.
     *
     * @param array<int, array<string, mixed>> $projectedBookings
     * @return array{paymentStatus: string, totalAmount: float, paidAmount: float, dueAmount: float}
     */
    public static function summarizeAppointmentPayment(array $projectedBookings): array
    {
        if (empty($projectedBookings)) {
            return array(
                'paymentStatus' => 'paid',
                'totalAmount'   => 0.0,
                'paidAmount'    => 0.0,
                'dueAmount'     => 0.0,
            );
        }

        $activeBookings = array_values(array_filter($projectedBookings, static function (array $booking): bool {
            $status = isset($booking['status']) ? (string) $booking['status'] : '';

            return $status !== 'canceled' && $status !== 'rejected';
        }));

        $sourceBookings = !empty($activeBookings) ? $activeBookings : $projectedBookings;

        $total       = 0.0;
        $paid        = 0.0;
        $due         = 0.0;
        $hasRefunded = false;

        foreach ($sourceBookings as $booking) {
            $total += isset($booking['totalAmount']) ? McpDataHelper::toFloat($booking['totalAmount']) : 0.0;
            $paid  += isset($booking['paidAmount']) ? McpDataHelper::toFloat($booking['paidAmount']) : 0.0;
            $due   += isset($booking['dueAmount']) ? McpDataHelper::toFloat($booking['dueAmount']) : 0.0;
            if (isset($booking['paymentStatus']) && $booking['paymentStatus'] === 'refunded') {
                $hasRefunded = true;
            }
        }

        $total = round($total, 2);
        $paid  = round($paid, 2);
        $due   = max(0.0, round($due, 2));

        if ($total <= 0.0) {
            $paymentStatus = $hasRefunded ? 'refunded' : 'paid';
        } elseif ($due <= 0.005) {
            $paymentStatus = ($hasRefunded && $paid <= 0.0) ? 'refunded' : 'paid';
        } elseif ($paid > 0.0) {
            $paymentStatus = 'partiallyPaid';
        } else {
            // Something is still due on a non-refunded booking, even if another booking was refunded.
            $paymentStatus = 'pending';
        }

        return array(
            'paymentStatus' => $paymentStatus,
            'totalAmount'   => $total,
            'paidAmount'    => $paid,
            'dueAmount'     => $due,
        );
    }

    /**
     * Check whether a projected appointment matches a requested paymentStatus filter.
     *
     * @param array<string, mixed> $appointment
     */
    public static function matchesPaymentStatusFilter(
        array $appointment,
        string $paymentFilter,
        ?string $statusFilter = null
    ): bool {
        $apptStatus    = isset($appointment['status']) ? (string) $appointment['status'] : '';
        $paymentStatus = isset($appointment['paymentStatus']) ? (string) $appointment['paymentStatus'] : '';
        $dueAmount     = isset($appointment['dueAmount']) ? McpDataHelper::toFloat($appointment['dueAmount']) : 0.0;

        if ($paymentFilter === 'unpaid') {
            $allowInactive = $statusFilter === 'canceled' || $statusFilter === 'rejected';
            if (!$allowInactive && ($apptStatus === 'canceled' || $apptStatus === 'rejected')) {
                return false;
            }

            return $dueAmount > 0.0 && ($paymentStatus === 'pending' || $paymentStatus === 'partiallyPaid');
        }

        return $paymentStatus === $paymentFilter;
    }

    /**
     * Filter and paginate grouped projected appointments by paymentStatus.
     *
     * @return array{appointments: object, filteredCount: int}
     */
    public static function filterProjectedAppointmentsByPayment(
        object $projected,
        string $paymentFilter,
        ?string $statusFilter,
        int $page,
        int $limit
    ): array {
        $matched = array();
        foreach (get_object_vars($projected) as $dateKey => $group) {
            if (!is_array($group) || empty($group['appointments']) || !is_array($group['appointments'])) {
                continue;
            }
            $dateLabel = isset($group['date']) ? (string) $group['date'] : (string) $dateKey;
            foreach ($group['appointments'] as $appointment) {
                if (is_array($appointment) && self::matchesPaymentStatusFilter($appointment, $paymentFilter, $statusFilter)) {
                    $matched[] = array(
                        'dateKey'     => (string) $dateKey,
                        'date'        => $dateLabel,
                        'appointment' => $appointment,
                    );
                }
            }
        }

        $filteredCount = count($matched);
        $offset        = max(0, ($page - 1) * $limit);
        $sliced        = array_slice($matched, $offset, $limit);

        $groupedOut = array();
        foreach ($sliced as $entry) {
            $dKey = $entry['dateKey'];
            if (!isset($groupedOut[$dKey])) {
                $groupedOut[$dKey] = array(
                    'date'         => $entry['date'],
                    'appointments' => array(),
                );
            }
            $groupedOut[$dKey]['appointments'][] = $entry['appointment'];
        }

        return array(
            'appointments'  => (object) $groupedOut,
            'filteredCount' => $filteredCount,
        );
    }

    /**
     * @param mixed $grouped
     * @return array{services: array<int, string>, providers: array<int, string>, customers: array<int, string>}
     */
    private static function resolveEntityNameMaps($grouped): array
    {
        $maps = array(
            'services'  => array(),
            'providers' => array(),
            'customers' => array(),
        );

        if (!is_array($grouped)) {
            return $maps;
        }

        $serviceIds  = array();
        $providerIds = array();
        $customerIds = array();

        foreach ($grouped as $group) {
            if (!is_array($group) || empty($group['appointments']) || !is_array($group['appointments'])) {
                continue;
            }
            foreach ($group['appointments'] as $appointment) {
                if (!is_array($appointment)) {
                    continue;
                }
                if (!empty($appointment['serviceId'])) {
                    $serviceIds[(int) $appointment['serviceId']] = true;
                }
                if (!empty($appointment['providerId'])) {
                    $providerIds[(int) $appointment['providerId']] = true;
                }
                if (!empty($appointment['bookings']) && is_array($appointment['bookings'])) {
                    foreach ($appointment['bookings'] as $booking) {
                        if (is_array($booking) && !empty($booking['customerId'])) {
                            $customerIds[(int) $booking['customerId']] = true;
                        }
                    }
                }
            }
        }

        try {
            $container = McpApplicationInvoker::getContainer();

            if (!empty($serviceIds)) {
                $serviceRepo = $container->get('domain.bookable.service.repository');
                if (is_object($serviceRepo) && method_exists($serviceRepo, 'getAllArrayIndexedById')) {
                    $collection = $serviceRepo->getAllArrayIndexedById(array_keys($serviceIds));
                    $items      = is_object($collection) && method_exists($collection, 'toArray')
                        ? $collection->toArray()
                        : (is_array($collection) ? $collection : array());
                    foreach ($items as $item) {
                        if (is_array($item) && !empty($item['id']) && !empty($item['name'])) {
                            $maps['services'][(int) $item['id']] = McpDataHelper::toString($item['name']);
                        }
                    }
                }
            }

            if (!empty($providerIds)) {
                $maps['providers'] = self::fetchUserNamesByIds(
                    $container,
                    'domain.users.providers.repository',
                    array_keys($providerIds)
                );
            }

            if (!empty($customerIds)) {
                $maps['customers'] = self::fetchUserNamesByIds(
                    $container,
                    'domain.users.customers.repository',
                    array_keys($customerIds)
                );
            }
        } catch (Throwable $e) {
            return $maps;
        }

        return $maps;
    }

    /**
     * @param mixed           $container
     * @param array<int, int> $ids
     * @return array<int, string>
     */
    private static function fetchUserNamesByIds($container, string $serviceKey, array $ids): array
    {
        $names = array();
        if (empty($ids) || !is_object($container) || !method_exists($container, 'get')) {
            return $names;
        }

        $repo = $container->get($serviceKey);
        if (!is_object($repo) || !method_exists($repo, 'getByIds')) {
            return $names;
        }

        $collection = $repo->getByIds($ids);
        $items      = is_object($collection) && method_exists($collection, 'toArray')
            ? $collection->toArray()
            : (is_array($collection) ? $collection : array());

        foreach ($items as $item) {
            if (!is_array($item) || empty($item['id'])) {
                continue;
            }
            $first = isset($item['firstName']) ? trim(McpDataHelper::toString($item['firstName'])) : '';
            $last  = isset($item['lastName']) ? trim(McpDataHelper::toString($item['lastName'])) : '';
            $full  = trim($first . ' ' . $last);
            if ($full !== '') {
                $names[(int) $item['id']] = $full;
            }
        }

        return $names;
    }
}
