<?php

/**
 * @copyright © Melograno Ventures. All rights reserved.
 * @licence   See LICENCE.md for license details.
 */

declare(strict_types=1);

namespace AmeliaBooking\Infrastructure\WP\MCP\Abilities\Customer;

use AmeliaBooking\Application\Controller\User\Customer\GetCustomersController;
use AmeliaBooking\Infrastructure\WP\MCP\Abilities\AbstractAmeliaAbility;
use AmeliaBooking\Infrastructure\WP\MCP\Resources\CustomerPreviewAppResource;
use AmeliaBooking\Infrastructure\WP\MCP\Support\McpApplicationInvoker;
use AmeliaBooking\Infrastructure\WP\MCP\Support\McpDataHelper;
use AmeliaBooking\Infrastructure\WP\MCP\Support\McpPermissions;
use DateTimeImmutable;
use WP_Error;

class ListCustomersAbility extends AbstractAmeliaAbility
{
    private const MAX_SEGMENT_SCAN_PAGES = 4;

    /** @var array<string, string> */
    private const SORT_MAP = array(
        'name'           => 'customer',
        '-name'          => '-customer',
        'lastBooking'    => 'last-booking',
        '-lastBooking'   => '-last-booking',
        'totalBookings'  => 'total-bookings',
        '-totalBookings' => '-total-bookings',
    );

    public function getName(): string
    {
        return 'amelia/list-customers';
    }

    protected function getLabel(): string
    {
        return __('List Customers', 'ameliabooking');
    }

    protected function getDescription(): string
    {
        return __(
            'Use when the user asks to look up a customer, find a client, segment inactive/lapsed clients who have not' .
            ' visited in X days, find clients with repeated no-shows, or before booking on behalf of an existing person.' .
            ' Returns customer IDs, contact details, total bookings, last booking date, daysSinceLastBooking, and' .
            ' noShowCount. Results are paginated (use page and limit; default 25 per page). Post-filtered segment scans' .
            ' inspect up to 2,000 matching customer records and set truncated=true when more records remain unscanned.',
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
        return CustomerPreviewAppResource::toolMeta();
    }

    /**
     * @return array<string, mixed>
     */
    protected function getInputSchema(): array
    {
        $properties = array(
            'limit'              => array(
                'type'        => 'integer',
                'minimum'     => 1,
                'maximum'     => 500,
                'description' => 'Number of customers per page (default 25, max 500). Use with page for pagination.',
            ),
            'search'             => array(
                'type'        => 'string',
                'description' => 'Search customers by name, email, or phone.',
            ),
            'page'               => array(
                'type'        => 'integer',
                'minimum'     => 1,
                'description' => 'Page number for pagination (default 1).',
            ),
            'inactiveDays'       => array(
                'type'        => 'integer',
                'minimum'     => 1,
                'maximum'     => 3650,
                'description' => 'Filter customers whose last booking was at least this many days ago (excludes clients with upcoming bookings).',
            ),
            'includeNeverBooked' => array(
                'type'        => 'boolean',
                'description' => 'When used with inactiveDays, also include customers with 0 bookings. Default: false.',
            ),
            'sort'               => array(
                'type'        => 'string',
                'enum'        => array_keys(self::SORT_MAP),
                'description' => 'Optional sort order (prefix "-" for descending).',
            ),
        );

        if (McpPermissions::isNoShowAvailable()) {
            $properties['minNoShows'] = array(
                'type'        => 'integer',
                'minimum'     => 1,
                'maximum'     => 100,
                'description' => 'Filter customers who have at least this many no-show bookings.',
            );
        }

        $properties['language'] = CustomerPreviewAppResource::languageSchemaProperty();

        return array(
            'type'                 => 'object',
            'default'              => array(),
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
                'users'         => array(
                    'type'  => 'array',
                    'items' => array(
                        'type'       => 'object',
                        'properties' => array(
                            'id'                   => array('type' => 'integer', 'description' => 'Customer ID'),
                            'firstName'            => array('type' => 'string'),
                            'lastName'             => array('type' => 'string'),
                            'email'                => array('type' => array('string', 'null')),
                            'phone'                => array('type' => array('string', 'null')),
                            'type'                 => array('type' => 'string', 'description' => 'Always "customer"'),
                            'status'               => array('type' => 'string'),
                            'gender'               => array('type' => array('string', 'null')),
                            'note'                 => array('type' => array('string', 'null')),
                            'totalBookings'        => array('type' => 'integer'),
                            'totalAppointments'    => array('type' => 'integer'),
                            'lastBooking'          => array('type' => array('string', 'null')),
                            'daysSinceLastBooking' => array('type' => array('integer', 'null')),
                            'noShowCount'          => array('type' => 'integer'),
                        ),
                    ),
                ),
                'filteredCount' => array('type' => 'integer'),
                'totalCount'    => array('type' => 'integer'),
                'noShowEnabled' => array('type' => 'boolean'),
                'truncated'     => array(
                    'type'        => 'boolean',
                    'description' => 'True when segment filtering reached the scan budget before checking all matching pages.',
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
        $params     = $pagination;

        if (!empty($input['search'])) {
            $params['search'] = sanitize_text_field((string) $input['search']);
        }

        $noShowEnabled = McpPermissions::isNoShowAvailable();
        $minNoShows    = null;
        if (isset($input['minNoShows']) && $input['minNoShows'] !== '') {
            if (!$noShowEnabled) {
                return new WP_Error(
                    'amelia_feature_unavailable',
                    __('No-show tracking is not available in your current Amelia plan or is disabled in settings.', 'ameliabooking'),
                    array('status' => 403)
                );
            }
            $minNoShows = McpDataHelper::toInt($input['minNoShows'], 0);
            if ($minNoShows < 1) {
                return new WP_Error(
                    'amelia_invalid_request',
                    __('minNoShows must be a positive integer (>= 1).', 'ameliabooking'),
                    array('status' => 400)
                );
            }
            if ($minNoShows === 1) {
                $params['noShow'] = array('1', '2', '3');
            } elseif ($minNoShows === 2) {
                $params['noShow'] = array('2', '3');
            } else {
                $params['noShow'] = array('3');
            }
        }

        $inactiveDays = null;
        if (isset($input['inactiveDays']) && $input['inactiveDays'] !== '') {
            $inactiveDays = McpDataHelper::toInt($input['inactiveDays'], 0);
            if ($inactiveDays < 1) {
                return new WP_Error(
                    'amelia_invalid_request',
                    __('inactiveDays must be a positive integer (>= 1).', 'ameliabooking'),
                    array('status' => 400)
                );
            }
        }

        $includeNeverBooked = isset($input['includeNeverBooked'])
            ? McpDataHelper::toBool($input['includeNeverBooked'], false)
            : false;

        if (isset($input['sort']) && McpDataHelper::toString($input['sort']) !== '') {
            $rawSort = trim(McpDataHelper::toString($input['sort']));
            if (!isset(self::SORT_MAP[$rawSort])) {
                return new WP_Error(
                    'amelia_invalid_request',
                    __('Invalid sort value.', 'ameliabooking'),
                    array('status' => 400)
                );
            }
            $params['sort'] = self::SORT_MAP[$rawSort];
        } elseif ($inactiveDays !== null) {
            $params['sort'] = 'last-booking';
        }

        $needsPostFilter = $inactiveDays !== null || ($minNoShows !== null && $minNoShows > 3);
        if ($needsPostFilter) {
            $params['page']  = 1;
            $params['limit'] = McpDataHelper::LIST_MAX_LIMIT;
        }

        $data = McpApplicationInvoker::invoke(GetCustomersController::class, $params, array(), 'GET');
        if ($data instanceof WP_Error) {
            return $data;
        }

        $data      = is_array($data) ? $data : array();
        $rawUsers  = isset($data['users']) && is_array($data['users']) ? $data['users'] : array();
        $truncated = false;

        if ($needsPostFilter) {
            $serverFilteredCount = isset($data['filteredCount']) ? (int) $data['filteredCount'] : count($rawUsers);
            $nextPage            = 2;
            while (
                count($rawUsers) < $serverFilteredCount
                && $nextPage <= self::MAX_SEGMENT_SCAN_PAGES
            ) {
                $pageParams         = $params;
                $pageParams['page'] = $nextPage;
                $pageData           = McpApplicationInvoker::invoke(GetCustomersController::class, $pageParams, array(), 'GET');
                if ($pageData instanceof WP_Error || !is_array($pageData) || empty($pageData['users']) || !is_array($pageData['users'])) {
                    break;
                }
                $rawUsers = array_merge($rawUsers, $pageData['users']);
                $nextPage++;
            }
            $truncated = count($rawUsers) < $serverFilteredCount;
        }

        $includeNotes = !McpPermissions::isProvider();
        $users        = self::projectCustomers($rawUsers, $includeNotes);

        if ($needsPostFilter) {
            $matched       = self::filterCustomerSegments($users, $inactiveDays, $includeNeverBooked, $minNoShows);
            $filteredCount = count($matched);
            $offset        = max(0, ($pagination['page'] - 1) * $pagination['limit']);
            $users         = array_slice($matched, $offset, $pagination['limit']);

            return array(
                'users'         => $users,
                'filteredCount' => $filteredCount,
                'totalCount'    => isset($data['totalCount']) ? (int) $data['totalCount'] : $filteredCount,
                'noShowEnabled' => $noShowEnabled,
                'truncated'     => $truncated,
            );
        }

        return array(
            'users'         => $users,
            'filteredCount' => isset($data['filteredCount']) ? (int) $data['filteredCount'] : count($users),
            'totalCount'    => isset($data['totalCount']) ? (int) $data['totalCount'] : count($users),
            'noShowEnabled' => $noShowEnabled,
            'truncated'     => false,
        );
    }

    public function checkPermission(): bool
    {
        return McpPermissions::canListCustomers();
    }

    /**
     * Compute calendar days elapsed since a booking datetime string (negative if in the future, null if empty).
     */
    public static function computeDaysSinceLastBooking(?string $lastBooking, ?DateTimeImmutable $today = null): ?int
    {
        if ($lastBooking === null) {
            return null;
        }

        $trimmed = trim($lastBooking);
        if ($trimmed === '' || strlen($trimmed) < 10) {
            return null;
        }

        $tz      = wp_timezone();
        $dateStr = substr($trimmed, 0, 10);
        $visitDt = McpDataHelper::parseDateTime($dateStr, 'Y-m-d', $tz);
        if ($visitDt === null) {
            return null;
        }

        $todayDt = $today !== null ? $today : new DateTimeImmutable('today', $tz);
        $diff    = $visitDt->diff($todayDt);
        $days    = (int) $diff->days;

        return $diff->invert === 1 ? -$days : $days;
    }

    /**
     * Filter projected customers by inactivity window and/or minimum no-show count.
     *
     * @param array<int, array<string, mixed>> $users
     * @return array<int, array<string, mixed>>
     */
    public static function filterCustomerSegments(
        array $users,
        ?int $inactiveDays,
        bool $includeNeverBooked = false,
        ?int $minNoShows = null
    ): array {
        $filtered = array();

        foreach ($users as $user) {
            if ($minNoShows !== null && $minNoShows > 0) {
                $noShows = isset($user['noShowCount']) ? McpDataHelper::toInt($user['noShowCount']) : 0;
                if ($noShows < $minNoShows) {
                    continue;
                }
            }

            if ($inactiveDays !== null && $inactiveDays > 0) {
                $totalBookings = isset($user['totalBookings']) ? McpDataHelper::toInt($user['totalBookings']) : 0;
                $daysSince     = isset($user['daysSinceLastBooking']) && is_int($user['daysSinceLastBooking'])
                    ? $user['daysSinceLastBooking']
                    : null;

                if ($daysSince === null || $totalBookings <= 0) {
                    if (!$includeNeverBooked) {
                        continue;
                    }
                } elseif ($daysSince < $inactiveDays) {
                    continue;
                }
            }

            $filtered[] = $user;
        }

        return $filtered;
    }

    /**
     * @param mixed                  $users
     * @param bool                   $includeNotes Whether to include internal customer notes (redacted for providers).
     * @param DateTimeImmutable|null $today        Optional reference date for deterministic unit tests.
     * @return array<int, array<string, mixed>>
     */
    public static function projectCustomers($users, bool $includeNotes = true, ?DateTimeImmutable $today = null): array
    {
        $tz            = wp_timezone();
        $todayDt       = $today !== null ? $today : new DateTimeImmutable('today', $tz);
        $noShowEnabled = McpPermissions::isNoShowAvailable();

        return McpDataHelper::mapList($users, function ($user) use ($includeNotes, $todayDt, $noShowEnabled) {
            $rawLast = !empty($user['lastBooking'])
                ? McpDataHelper::toString($user['lastBooking'])
                : (!empty($user['lastAppointment']) ? McpDataHelper::toString($user['lastAppointment']) : null);

            $totalAppointments = isset($user['totalAppointments'])
                ? McpDataHelper::toInt($user['totalAppointments'])
                : (isset($user['countAppointmentBookings']) ? McpDataHelper::toInt($user['countAppointmentBookings']) : 0);

            $totalBookings = isset($user['totalBookings'])
                ? McpDataHelper::toInt($user['totalBookings'])
                : $totalAppointments;

            $noShowCount = $noShowEnabled && isset($user['noShowCount'])
                ? max(0, McpDataHelper::toInt($user['noShowCount']))
                : 0;

            return array(
                'id'                   => isset($user['id']) ? (int) $user['id'] : 0,
                'firstName'            => isset($user['firstName']) ? (string) $user['firstName'] : '',
                'lastName'             => isset($user['lastName']) ? (string) $user['lastName'] : '',
                'email'                => !empty($user['email']) ? (string) $user['email'] : null,
                'phone'                => !empty($user['phone']) ? (string) $user['phone'] : null,
                'type'                 => isset($user['type']) ? (string) $user['type'] : 'customer',
                'status'               => isset($user['status']) ? (string) $user['status'] : '',
                'gender'               => !empty($user['gender']) ? (string) $user['gender'] : null,
                'note'                 => $includeNotes && !empty($user['note']) ? (string) $user['note'] : null,
                'totalBookings'        => $totalBookings,
                'totalAppointments'    => $totalAppointments,
                'lastBooking'          => $rawLast,
                'daysSinceLastBooking' => self::computeDaysSinceLastBooking($rawLast, $todayDt),
                'noShowCount'          => $noShowCount,
            );
        });
    }
}
