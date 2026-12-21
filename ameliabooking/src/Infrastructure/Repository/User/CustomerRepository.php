<?php

namespace AmeliaBooking\Infrastructure\Repository\User;

use AmeliaBooking\Domain\Collection\Collection;
use AmeliaBooking\Domain\Common\Exceptions\InvalidArgumentException;
use AmeliaBooking\Domain\Entity\User\AbstractUser;
use AmeliaBooking\Domain\Repository\User\CustomerRepositoryInterface;
use AmeliaBooking\Domain\Services\DateTime\DateTimeService;
use AmeliaBooking\Domain\ValueObjects\String\BookingStatus;
use AmeliaBooking\Domain\ValueObjects\String\Status;
use AmeliaBooking\Infrastructure\Common\LikeSearchHelper;
use AmeliaBooking\Infrastructure\Common\Exceptions\QueryExecutionException;
use AmeliaBooking\Infrastructure\WP\InstallActions\DB\Bookable\PackagesCustomersTable;
use AmeliaBooking\Infrastructure\WP\InstallActions\DB\Booking\AppointmentsTable;
use AmeliaBooking\Infrastructure\WP\InstallActions\DB\Booking\CustomerBookingsTable;
use AmeliaBooking\Infrastructure\WP\InstallActions\DB\Booking\CustomerBookingsToEventsPeriodsTable;
use AmeliaBooking\Infrastructure\WP\InstallActions\DB\Booking\EventsPeriodsTable;
use AmeliaBooking\Infrastructure\WP\InstallActions\DB\User\WPUsersTable;

/**
 * Class UserRepository
 *
 * @package AmeliaBooking\Infrastructure\Repository
 */
class CustomerRepository extends UserRepository implements CustomerRepositoryInterface
{
    /**
     * @param     $criteria
     * @param int $itemsPerPage
     *
     * @return array
     * @throws QueryExecutionException
     * @throws \Exception
     */
    public function getFiltered($criteria, $itemsPerPage = null): array
    {
        try {
            $wpUserTable       = WPUsersTable::getTableName();
            $bookingsTable     = CustomerBookingsTable::getTableName();
            $appointmentsTable = AppointmentsTable::getTableName();
            $eventsPeriodsTable = EventsPeriodsTable::getTableName();
            $bookingsEventsPeriodsTable = CustomerBookingsToEventsPeriodsTable::getTableName();
            $packagesCustomersTable = PackagesCustomersTable::getTableName();

            $params = [
                ':type_customer'        => AbstractUser::USER_ROLE_CUSTOMER,
                ':type_admin'           => AbstractUser::USER_ROLE_ADMIN,
            ];

            $joinWithBookings = empty($criteria['ignoredBookings']);

            $where = [
                'u.type IN (:type_customer, :type_admin)',
            ];

            // u.id breaks ties so paging is deterministic. Without it, customers that
            // share a sort value (a blank name, the same lastBooking) come back in
            // whatever order the plan happens to produce, which can move a row between
            // pages between two requests. Unsorted calls are paged too, so they get the
            // same guarantee by default.
            $order = 'ORDER BY u.id ASC';

            if (!empty($criteria['sort'])) {
                $column      = $criteria['sort'][0] === '-' ? substr($criteria['sort'], 1) : $criteria['sort'];

                $orderColumns = [
                    'customer'        => 'CONCAT(u.firstName, \' \', u.lastName)',
                    'total-bookings'  => 'totalBookings',
                ];
                $orderColumn = $orderColumns[$column] ?? 'lastBooking';

                $orderDirection = $criteria['sort'][0] === '-' ? 'DESC' : 'ASC';

                $order = "ORDER BY {$orderColumn} {$orderDirection}, u.id ASC";

                $joinWithBookings = $column !== 'customer' || $joinWithBookings;
            }

            if (!empty($criteria['search'])) {
                $terms = preg_split('/\s+/', trim($criteria['search']));
                $termIndex = 0;

                foreach ($terms as $term) {
                    $param = ":search{$termIndex}";
                    $params[$param] = LikeSearchHelper::contains($term);

                    $where[] = "(
                        u.firstName LIKE {$param}
                        OR u.lastName LIKE {$param}
                        OR u.email LIKE {$param}
                        OR u.phone LIKE {$param}
                        OR u.note LIKE {$param}
                        OR wpu.display_name LIKE {$param}
                        OR u.id LIKE {$param}
                    )";

                    $termIndex++;
                }
            }

            $customersInList = '';

            if (!empty($criteria['customers'])) {
                $customersCriteria = [];

                foreach ((array)$criteria['customers'] as $key => $customerId) {
                    $params[":customerId$key"] = $customerId;
                    $customersCriteria[]       = ":customerId$key";
                }

                $customersInList = implode(', ', $customersCriteria);

                $where[] = 'u.id IN (' . $customersInList . ')';
            }

            $statsFields = '
                NULL as lastBooking,
                NULL as lastAppointment,
                NULL as lastEvent,
                0 as totalBookings,
                0 as countPendingAppointments,
                0 as countAppointmentBookings,
                0 as countEventBookings,
            ';

            $statsJoins = '';

            if ($joinWithBookings) {
                $params[':bookingPendingStatus'] = BookingStatus::PENDING;
                $params[':bookingNoShowStatus']  = BookingStatus::NO_SHOW;

                $statsFields = "
                    COALESCE(GREATEST(cbs.lastAppointment, cbs.lastEvent),
                     cbs.lastAppointment, cbs.lastEvent, pcs.lastPackage) as lastBooking,
                    cbs.lastAppointment as lastAppointment,
                    cbs.lastEvent as lastEvent,
                    pcs.lastPackage as lastPackage,
                    COALESCE(cbs.totalBookings, 0) as totalBookings,
                    COALESCE(cbs.countPendingAppointments, 0) as countPendingAppointments,
                    COALESCE(cbs.countAppointmentBookings, 0) as countAppointmentBookings,
                    COALESCE(cbs.countEventBookings, 0) as countEventBookings,
                    COALESCE(pcs.countPackagePurchases, 0) as countPackagePurchases,
                ";

                // Aggregate per customer *before* joining, so each source table is scanned
                // once instead of once per customer. When the caller already knows which
                // customers it wants, push that list down so the aggregates only cover them.
                $statsBookingsWhere = $customersInList ? "WHERE cb.customerId IN ({$customersInList})" : '';
                $statsPackagesWhere = $customersInList ? "WHERE pc.customerId IN ({$customersInList})" : '';

                $statsJoins = "
                    LEFT JOIN (
                        SELECT
                            cb.customerId as customerId,
                            MAX(app.bookingStart) as lastAppointment,
                            MAX(ep.periodStart) as lastEvent,
                            COUNT(DISTINCT cb.id) as totalBookings,
                            COUNT(DISTINCT CASE WHEN cb.status = :bookingPendingStatus THEN cb.id ELSE NULL END) as countPendingAppointments,
                            COUNT(DISTINCT CASE WHEN cb.appointmentId IS NOT NULL THEN cb.id ELSE NULL END) as countAppointmentBookings,
                            COUNT(DISTINCT CASE WHEN cb.appointmentId IS NULL THEN cb.id ELSE NULL END) as countEventBookings,
                            COUNT(DISTINCT CASE WHEN cb.status = :bookingNoShowStatus THEN cb.id ELSE NULL END) as countNoShow
                        FROM {$bookingsTable} cb
                        LEFT JOIN {$appointmentsTable} app ON app.id = cb.appointmentId
                        LEFT JOIN {$bookingsEventsPeriodsTable} bep ON bep.customerBookingId = cb.id
                        LEFT JOIN {$eventsPeriodsTable} ep ON ep.id = bep.eventPeriodId
                        {$statsBookingsWhere}
                        GROUP BY cb.customerId
                    ) cbs ON cbs.customerId = u.id
                    LEFT JOIN (
                        SELECT
                            pc.customerId as customerId,
                            COUNT(*) as countPackagePurchases,
                            MAX(pc.purchased) as lastPackage
                        FROM {$packagesCustomersTable} pc
                        {$statsPackagesWhere}
                        GROUP BY pc.customerId
                    ) pcs ON pcs.customerId = u.id
                ";

                if (!empty($criteria['noShow'])) {
                    $noShowCriteria = [];

                    foreach ($criteria['noShow'] as $index => $noShowId) {
                        $param = ':noShow' . $index;
                        $params[$param] = $noShowId;
                        $noShowCriteria[] = '(COALESCE(cbs.countNoShow, 0) ' .
                            ($noShowId === "3" ? '>=' : '=') . ' ' . $param . ')';
                    }

                    $where[] = '(' . implode(' OR ', $noShowCriteria) . ')';
                }
            }

            $where = $where ? 'WHERE ' . implode(' AND ', $where) : '';

            $limit = $this->getLimit(
                !empty($criteria['page']) ? (int)$criteria['page'] : 0,
                (int)$itemsPerPage
            );

            $statement = $this->connection->prepare(
                "SELECT 
                u.id as id,
                u.status as status,
                u.firstName as firstName,
                u.lastName as lastName,
                u.email as email,
                u.phone as phone,
                u.countryPhoneIso AS countryPhoneIso,
                u.gender as gender,
                u.externalId as externalId,
                u.translations as translations,
                IF(u.birthday IS NOT NULL, u.birthday , '') as birthday,
                u.note as note,
                u.customFields as customFields,
                {$statsFields}
                IF(wpu.display_name IS NOT NULL, wpu.display_name , '') as wpName
                FROM {$this->table} as u
                LEFT JOIN {$wpUserTable} wpu ON u.externalId = wpu.id
                {$statsJoins}
                {$where}
                {$order}
                {$limit}"
            );

            $statement->execute($params);

            $rows = $statement->fetchAll();
        } catch (\Exception $e) {
            throw new QueryExecutionException('Unable to get data from ' . __CLASS__ . '. ' . $e->getMessage(), $e->getCode(), $e);
        }

        $items = [];
        foreach ($rows as $row) {
            $row['id']         = (int)$row['id'];
            $row['externalId'] = $row['externalId'] === null ? $row['externalId'] : (int)$row['externalId'];
            $row['lastBooking'] = !empty($row['lastBooking']) ? DateTimeService::getCustomDateTimeFromUtc($row['lastBooking']) : $row['lastBooking'];
            $row['lastAppointment'] = !empty($row['lastAppointment']) ?
                DateTimeService::getCustomDateTimeFromUtc($row['lastAppointment']) :
                $row['lastAppointment'];
            $row['lastEvent'] = !empty($row['lastEvent']) ? DateTimeService::getCustomDateTimeFromUtc($row['lastEvent']) : $row['lastEvent'];
            $row['lastPackage'] = !empty($row['lastPackage']) ? DateTimeService::getCustomDateTimeFromUtc($row['lastPackage']) : null;

            $row['totalBookings'] = (int)$row['totalBookings'];
            $row['totalAppointments'] = (int)$row['countAppointmentBookings'];
            $row['totalEvents'] = (int)$row['countEventBookings'];
            $row['totalPackages'] = !empty($row['countPackagePurchases']) ? (int)$row['countPackagePurchases'] : 0;

            // Fix for customFields being encoded multiple times
            if ($row['customFields'] && !is_array(json_decode($row['customFields'], true))) {
                $row['customFields'] = null;
            }

            $items[$row['id']] = $row;
        }

        return $items;
    }

    /**
     * @param $criteria
     *
     * @return int
     * @throws QueryExecutionException
     */
    public function getCount($criteria): int
    {
        $wpUserTable = WPUsersTable::getTableName();

        $params = [
            ':type_customer' => AbstractUser::USER_ROLE_CUSTOMER,
            ':type_admin'    => AbstractUser::USER_ROLE_ADMIN,
        ];

        $where = [
            'u.type IN (:type_customer, :type_admin)',
        ];

        if (!empty($criteria['search'])) {
            $terms = preg_split('/\s+/', trim($criteria['search']));
            $termIndex = 0;

            foreach ($terms as $term) {
                $param = ":search{$termIndex}";
                $params[$param] = LikeSearchHelper::contains($term);

                $where[] = "(
                        u.firstName LIKE {$param}
                        OR u.lastName LIKE {$param}
                        OR u.email LIKE {$param}
                        OR u.phone LIKE {$param}
                        OR u.note LIKE {$param}
                        OR wpu.display_name LIKE {$param}
                        OR u.id LIKE {$param}
                    )";

                $termIndex++;
            }
        }

        if (!empty($criteria['customers'])) {
            $customersCriteria = [];

            foreach ((array)$criteria['customers'] as $key => $customerId) {
                $params[":customerId$key"] = $customerId;
                $customersCriteria[]       = ":customerId$key";
            }

            $where[] = 'u.id IN (' . implode(', ', $customersCriteria) . ')';
        }

        $noShowJoin = '';

        if (!empty($criteria['noShow'])) {
            $bookingsTable = CustomerBookingsTable::getTableName();

            $params[':bookingNoShowStatus'] = BookingStatus::NO_SHOW;

            // Count no-shows per customer once, rather than re-scanning the bookings table
            // with a correlated subquery for every customer row.
            $noShowJoin = "
                LEFT JOIN (
                    SELECT cb.customerId as customerId, COUNT(*) as countNoShow
                    FROM {$bookingsTable} cb
                    WHERE cb.status = :bookingNoShowStatus
                    GROUP BY cb.customerId
                ) ns ON ns.customerId = u.id
            ";

            $noShowCriteria = [];

            foreach ($criteria['noShow'] as $index => $noShowId) {
                $param = ':noShow' . $index;
                $params[$param] = $noShowId;
                $noShowCriteria[] = 'COALESCE(ns.countNoShow, 0) ' .
                    ($noShowId === "3" ? '>=' : '=') . ' ' . $param;
            }

            $where[] = '(' . implode(' OR ', $noShowCriteria) . ')';
        }

        $where = $where ? 'WHERE ' . implode(' AND ', $where) : '';

        try {
            $statement = $this->connection->prepare(
                "SELECT COUNT(*) as count
                FROM {$this->table} as u 
                LEFT JOIN {$wpUserTable} wpu ON u.externalId = wpu.id
                {$noShowJoin}
                $where
                "
            );

            $statement->execute($params);

            $rows = $statement->fetch()['count'];
        } catch (\Exception $e) {
            throw new QueryExecutionException('Unable to get data from ' . __CLASS__ . '. ' . $e->getMessage(), $e->getCode(), $e);
        }

        return (int)$rows;
    }

    /**
     * @throws QueryExecutionException
     * @throws InvalidArgumentException
     */
    public function getKnownAttendees(int $bookerId): Collection
    {
        $bookingsTable = CustomerBookingsTable::getTableName();

        $packagesCustomersTable = PackagesCustomersTable::getTableName();

        try {
            $statement = $this->connection->prepare(
                "SELECT u.*
                FROM {$this->table} u
                WHERE u.type = 'customer' AND u.id <> :bookerId AND (
                    u.id IN (SELECT cb.customerId FROM {$bookingsTable} cb WHERE cb.bookedById = :bookerId) OR
                    u.id IN (SELECT pc.customerId FROM {$packagesCustomersTable} pc WHERE pc.bookedById = :bookerId)
                )
                ORDER BY u.id"
            );

            $statement->execute([':bookerId' => $bookerId]);

            $rows = $statement->fetchAll();
        } catch (\Exception $e) {
            throw new QueryExecutionException('Unable to get data from ' . __CLASS__ . '. ' . $e->getMessage(), $e->getCode(), $e);
        }

        $items = new Collection();

        foreach ($rows as $row) {
            $items->addItem(call_user_func([static::FACTORY, 'create'], $row), $row['id']);
        }

        return $items;
    }

    /**
     * @param string $phone
     *
     * @return array
     * @throws QueryExecutionException
     * @throws \Exception
     */
    public function getByPhoneNumber($phone)
    {
        try {
            $params[':phone'] = '+' . $phone;

            $statement = $this->connection->prepare(
                "SELECT 
                u.id as id,
                u.status as status,
                u.firstName as firstName,
                u.lastName as lastName,
                u.email as email,
                u.phone as phone,
                u.countryPhoneIso AS countryPhoneIso,
                u.gender as gender,
                u.externalId as externalId,
                IF(u.birthday IS NOT NULL, u.birthday , '') as birthday,
                u.note as note 
                FROM {$this->table} as u
                WHERE u.type = 'customer' AND phone = :phone"
            );

            $statement->execute($params);

            $rows = $statement->fetchAll();
        } catch (\Exception $e) {
            throw new QueryExecutionException('Unable to get data from ' . __CLASS__ . '. ' . $e->getMessage(), $e->getCode(), $e);
        }

        return $rows;
    }

    /**
     * @param array $criteria
     *
     * @return Collection
     * @throws QueryExecutionException
     * @throws InvalidArgumentException
     * @throws InvalidArgumentException
     */
    public function getByCriteria($criteria = [])
    {
        $params = [];

        $where = [];

        $fields = '
            u.id AS id,
            u.type AS type,
            u.firstName AS firstName,
            u.lastName AS lastName,
            u.email AS email,
            u.note AS note,
            u.phone AS phone,
            u.countryPhoneIso AS countryPhoneIso,
            u.gender AS gender,
            u.birthday AS birthday,
            u.status AS status
        ';

        if (!empty($criteria['ids'])) {
            $queryIds = [];

            foreach ($criteria['ids'] as $index => $value) {
                $param = ':id' . $index;

                $queryIds[] = $param;

                $params[$param] = $value;
            }

            $where[] = 'u.id IN (' . implode(', ', $queryIds) . ')';
        }

        $where = $where ? 'WHERE ' . implode(' AND ', $where) : '';

        try {
            $statement = $this->connection->prepare(
                "SELECT
                {$fields}
                FROM {$this->table} u
                {$where}"
            );

            $statement->execute($params);

            $rows = $statement->fetchAll();
        } catch (\Exception $e) {
            throw new QueryExecutionException('Unable to find event by id in ' . __CLASS__ . '. ' . $e->getMessage(), $e->getCode(), $e);
        }

        $items = new Collection();

        foreach ($rows as $row) {
            $row['type'] = 'customer';

            $items->addItem(call_user_func([static::FACTORY, 'create'], $row), $row['id']);
        }

        return $items;
    }
}
