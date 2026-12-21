<?php

/**
 * @copyright © Melograno Ventures. All rights reserved.
 * @licence   See LICENCE.md for license details.
 */

namespace AmeliaBooking\Infrastructure\Repository\Review;

use AmeliaBooking\Domain\Common\Exceptions\InvalidArgumentException;
use AmeliaBooking\Domain\Entity\Review\Review;
use AmeliaBooking\Domain\Factory\Review\ReviewFactory;
use AmeliaBooking\Domain\Repository\Review\ReviewRepositoryInterface;
use AmeliaBooking\Domain\Services\DateTime\DateTimeService;
use AmeliaBooking\Domain\ValueObjects\String\BookingStatus;
use AmeliaBooking\Infrastructure\Common\Exceptions\QueryExecutionException;
use AmeliaBooking\Infrastructure\Connection;
use AmeliaBooking\Infrastructure\Repository\AbstractRepository;
use AmeliaBooking\Infrastructure\WP\InstallActions\DB\Bookable\CategoriesTable;
use AmeliaBooking\Infrastructure\WP\InstallActions\DB\Bookable\ServicesTable;
use AmeliaBooking\Infrastructure\WP\InstallActions\DB\Booking\AppointmentsTable;
use AmeliaBooking\Infrastructure\WP\InstallActions\DB\Booking\CustomerBookingsTable;
use AmeliaBooking\Infrastructure\WP\InstallActions\DB\User\UsersTable;

/**
 * Class ReviewRepository
 *
 * @package AmeliaBooking\Infrastructure\Repository\Review
 */
class ReviewRepository extends AbstractRepository implements ReviewRepositoryInterface
{
    /** @var string */
    protected $usersTable;

    /** @var string */
    protected $appointmentsTable;

    /** @var string */
    protected $customerBookingsTable;

    /** @var string */
    protected $servicesTable;

    /** @var string */
    protected $categoriesTable;

    public function __construct(Connection $connection, string $table)
    {
        parent::__construct($connection, $table);

        $this->usersTable            = UsersTable::getTableName();
        $this->appointmentsTable     = AppointmentsTable::getTableName();
        $this->customerBookingsTable = CustomerBookingsTable::getTableName();
        $this->servicesTable         = ServicesTable::getTableName();
        $this->categoriesTable       = CategoriesTable::getTableName();
    }

    /**
     * @param int $id
     *
     * @throws QueryExecutionException
     * @throws InvalidArgumentException
     */
    public function getById($id): ?Review
    {
        try {
            $statement = $this->connection->prepare(
                "SELECT * FROM {$this->table} WHERE id = :id"
            );

            $statement->execute([':id' => (int)$id]);

            $row = $statement->fetch();
        } catch (\Exception $e) {
            throw new QueryExecutionException('Unable to find review by id in ' . __CLASS__ . '. ' . $e->getMessage(), $e->getCode(), $e);
        }

        return $row ? ReviewFactory::create($row) : null;
    }

    /**
     * @throws QueryExecutionException
     */
    public function getFiltered(array $criteria, int $limit): array
    {
        $params = [];

        $where = $this->buildWhereClause($criteria, $params);

        $order = $this->buildOrderClause($criteria);

        $page  = !empty($criteria['page']) ? (int)$criteria['page'] : 1;
        $page  = max(1, $page);
        $limit = (int)$limit;

        $offset = $limit > 0 ? ($page - 1) * $limit : 0;

        $limitClause = $limit > 0 ? "LIMIT {$limit} OFFSET {$offset}" : '';

        try {
            $statement = $this->connection->prepare(
                "SELECT
                    r.id,
                    r.rating,
                    r.review,
                    r.status,
                    r.customerBookingId,
                    r.appointmentId,
                    r.customerId,
                    r.providerId,
                    r.serviceId,
                    r.categoryId,
                    r.created,
                    cu.firstName AS customerFirstName,
                    cu.lastName AS customerLastName,
                    cu.email AS customerEmail,
                    cu.phone AS customerPhone,
                    pr.firstName AS providerFirstName,
                    pr.lastName AS providerLastName,
                    pr.pictureFullPath AS providerPictureFullPath,
                    s.name AS serviceName,
                    s.pictureThumbPath AS servicePictureThumbPath,
                    c.name AS categoryName,
                    a.bookingStart AS appointmentBookingStart,
                    a.bookingEnd AS appointmentBookingEnd
                FROM {$this->table} r
                LEFT JOIN {$this->usersTable} cu ON cu.id = r.customerId
                LEFT JOIN {$this->usersTable} pr ON pr.id = r.providerId
                LEFT JOIN {$this->servicesTable} s ON s.id = r.serviceId
                LEFT JOIN {$this->categoriesTable} c ON c.id = r.categoryId
                LEFT JOIN {$this->appointmentsTable} a ON a.id = r.appointmentId
                WHERE 1 = 1 {$where}
                {$order}
                {$limitClause}"
            );

            $statement->execute($params);

            return $this->formatRows($statement->fetchAll());
        } catch (\Exception $e) {
            throw new QueryExecutionException('Unable to get reviews in ' . __CLASS__ . '. ' . $e->getMessage(), $e->getCode(), $e);
        }
    }

    /**
     * @throws QueryExecutionException
     */
    public function getCount(array $criteria): int
    {
        $params = [];

        $where = $this->buildWhereClause($criteria, $params);

        $joins = '';
        if (!empty($criteria['search'])) {
            $joins = "
                LEFT JOIN {$this->usersTable} cu ON cu.id = r.customerId
                LEFT JOIN {$this->usersTable} pr ON pr.id = r.providerId
                LEFT JOIN {$this->servicesTable} s ON s.id = r.serviceId
                LEFT JOIN {$this->categoriesTable} c ON c.id = r.categoryId";
        }

        try {
            $statement = $this->connection->prepare(
                "SELECT COUNT(r.id) AS count
                FROM {$this->table} r
                LEFT JOIN {$this->appointmentsTable} a ON a.id = r.appointmentId
                {$joins}
                WHERE 1 = 1 {$where}"
            );

            $statement->execute($params);

            $row = $statement->fetch();

            return $row ? (int)$row['count'] : 0;
        } catch (\Exception $e) {
            throw new QueryExecutionException('Unable to count reviews in ' . __CLASS__ . '. ' . $e->getMessage(), $e->getCode(), $e);
        }
    }

    /**
     * @throws QueryExecutionException
     */
    public function getStats(): array
    {
        try {
            $statement = $this->connection->prepare(
                "SELECT
                    COUNT(id) AS total,
                    SUM(CASE WHEN status = 'pending' THEN 1 ELSE 0 END) AS pending,
                    SUM(CASE WHEN status = 'approved' THEN 1 ELSE 0 END) AS approved,
                    SUM(CASE WHEN status = 'rejected' THEN 1 ELSE 0 END) AS rejected,
                    AVG(CASE WHEN status = 'approved' THEN rating END) AS averageRating
                FROM {$this->table}
                WHERE {$this->submittedReviewSql('')}"
            );

            $statement->execute();

            $row = $statement->fetch();

            return [
                'total'         => (int)($row['total'] ?? 0),
                'pending'       => (int)($row['pending'] ?? 0),
                'approved'      => (int)($row['approved'] ?? 0),
                'rejected'      => (int)($row['rejected'] ?? 0),
                'averageRating' => $row['averageRating'] !== null ? round((float)$row['averageRating'], 1) : 0,
            ];
        } catch (\Exception $e) {
            throw new QueryExecutionException('Unable to get review stats in ' . __CLASS__ . '. ' . $e->getMessage(), $e->getCode(), $e);
        }
    }

    /**
     * @throws QueryExecutionException
     */
    public function getAggregates(string $entityType, array $criteria, int $limit): array
    {
        $query = $this->buildAggregatesQuery($entityType, $criteria, false);

        if ($query === null) {
            return [];
        }

        $page  = !empty($criteria['page']) ? (int)$criteria['page'] : 1;
        $page  = max(1, $page);
        $limit = (int)$limit;
        $offset = $limit > 0 ? ($page - 1) * $limit : 0;
        $limitClause = $limit > 0 ? "LIMIT {$limit} OFFSET {$offset}" : '';

        try {
            $statement = $this->connection->prepare($query['sql'] . ' ' . $limitClause);

            $statement->execute($query['params']);

            $rows = $statement->fetchAll();

            foreach ($rows as &$row) {
                $row['entityId']      = (int)$row['entityId'];
                $row['averageRating'] = $row['averageRating'] !== null ? round((float)$row['averageRating'], 1) : null;
                $row['reviewCount']   = (int)$row['reviewCount'];
            }

            return $rows;
        } catch (\Exception $e) {
            throw new QueryExecutionException('Unable to get review aggregates in ' . __CLASS__ . '. ' . $e->getMessage(), $e->getCode(), $e);
        }
    }

    /**
     * @throws QueryExecutionException
     */
    public function getAggregatesCount(string $entityType, array $criteria): int
    {
        $query = $this->buildAggregatesQuery($entityType, $criteria, true);

        if ($query === null) {
            return 0;
        }

        try {
            $statement = $this->connection->prepare($query['sql']);

            $statement->execute($query['params']);

            $row = $statement->fetch();

            return $row ? (int)$row['count'] : 0;
        } catch (\Exception $e) {
            throw new QueryExecutionException('Unable to get review aggregates count in ' . __CLASS__ . '. ' . $e->getMessage(), $e->getCode(), $e);
        }
    }

    /**
     * @return array<int, array{id: int, averageRating: float, reviewCount: int}>
     *
     * @throws QueryExecutionException
     */
    public function getApprovedRatingSummaries(string $entityType): array
    {
        $column = $this->getPublicEntityColumn($entityType);

        if ($column === null) {
            return [];
        }

        try {
            $statement = $this->connection->prepare(
                "SELECT
                    r.{$column} AS entityId,
                    AVG(r.rating) AS averageRating,
                    COUNT(r.id) AS reviewCount
                FROM {$this->table} r
                WHERE r.status = 'approved' AND {$this->submittedReviewSql()}
                GROUP BY r.{$column}"
            );

            $statement->execute();

            $summaries = [];

            foreach ($statement->fetchAll() as $row) {
                $summaries[] = [
                    'id'            => (int)$row['entityId'],
                    'averageRating' => round((float)$row['averageRating'], 1),
                    'reviewCount'   => (int)$row['reviewCount'],
                ];
            }

            return $summaries;
        } catch (\Exception $e) {
            throw new QueryExecutionException('Unable to get rating summaries in ' . __CLASS__ . '. ' . $e->getMessage(), $e->getCode(), $e);
        }
    }

    private function getPublicEntityColumn(string $entityType): ?string
    {
        switch ($entityType) {
            case 'employee':
                return 'providerId';
            case 'service':
                return 'serviceId';
            default:
                return null;
        }
    }

    /**
     * @throws QueryExecutionException
     */
    public function updateStatus(int $id, string $status): bool
    {
        try {
            $statement = $this->connection->prepare(
                "UPDATE {$this->table} SET status = :status WHERE id = :id"
            );

            $statement->execute([
                ':status' => $status,
                ':id'     => $id,
            ]);

            return $statement->rowCount() > 0;
        } catch (\Exception $e) {
            throw new QueryExecutionException('Unable to update review status in ' . __CLASS__ . '. ' . $e->getMessage(), $e->getCode(), $e);
        }
    }

    /**
     * @throws QueryExecutionException
     */
    public function delete($id): bool
    {
        try {
            $statement = $this->connection->prepare(
                "DELETE FROM {$this->table} WHERE id = :id"
            );

            $statement->execute([':id' => $id]);

            return $statement->rowCount() > 0;
        } catch (\Exception $e) {
            throw new QueryExecutionException('Unable to delete review in ' . __CLASS__ . '. ' . $e->getMessage(), $e->getCode(), $e);
        }
    }

    /**
     * Removes the review (or the still unused review token) that belongs to a booking being deleted.
     * Unlike delete(), a booking with no review is the normal case, so "nothing matched" is a success.
     *
     * @throws QueryExecutionException
     */
    public function deleteByCustomerBookingId(int $customerBookingId): bool
    {
        try {
            $statement = $this->connection->prepare(
                "DELETE FROM {$this->table} WHERE customerBookingId = :customerBookingId"
            );

            $statement->execute([':customerBookingId' => $customerBookingId]);

            return true;
        } catch (\Exception $e) {
            throw new QueryExecutionException(
                'Unable to delete reviews by customer booking id in ' . __CLASS__ . '. ' . $e->getMessage(),
                $e->getCode(),
                $e
            );
        }
    }

    /**
     * @return array{sql: string, params: array<string, mixed>}|null
     */
    private function buildAggregatesQuery(string $entityType, array $criteria, bool $countOnly): ?array
    {
        $params = [];
        $aggregateCriteria = $criteria;
        unset($aggregateCriteria['search']);
        $reviewWhere = $this->buildWhereClause($aggregateCriteria, $params);

        // A rejected review has been moderated out, so it is not counted unless the admin filters for it.
        // The average itself only ever uses approved reviews - the rating customers will be shown.
        if (empty($criteria['statuses'])) {
            $reviewWhere .= " AND r.status <> 'rejected'";
        }

        switch ($entityType) {
            case 'employee':
                $select = 'e.id AS entityId, e.firstName AS firstName, e.lastName AS lastName, e.pictureFullPath AS pictureFullPath';
                $from = "{$this->usersTable} e";
                $entityJoins = '';
                $joinOn = 'filtered.providerId = e.id';
                $groupBy = 'e.id';
                $entityWhere = "e.type = 'provider'";

                if (!empty($criteria['providers'])) {
                    $entityWhere .= $this->buildInClause('e.id', 'entityProvider', $criteria['providers'], $params);
                }

                if (!empty($criteria['search'])) {
                    $entityWhere .= ' AND (e.firstName LIKE :entitySearch OR e.lastName LIKE :entitySearch)';
                    $params[':entitySearch'] = '%' . $criteria['search'] . '%';
                }
                break;
            case 'service':
                $select = 's.id AS entityId, COALESCE(s.name, \'\') AS name, COALESCE(c.name, \'\') AS categoryName';
                $from = "{$this->servicesTable} s";
                $entityJoins = "LEFT JOIN {$this->categoriesTable} c ON c.id = s.categoryId";
                $joinOn = 'filtered.serviceId = s.id';
                $groupBy = 's.id';
                $entityWhere = '1 = 1';

                if (!empty($criteria['services'])) {
                    $entityWhere .= $this->buildInClause('s.id', 'entityService', $criteria['services'], $params);
                }

                if (!empty($criteria['categories'])) {
                    $entityWhere .= $this->buildInClause('s.categoryId', 'entityCategory', $criteria['categories'], $params);
                }

                if (!empty($criteria['search'])) {
                    $entityWhere .= ' AND (s.name LIKE :entitySearch OR c.name LIKE :entitySearch)';
                    $params[':entitySearch'] = '%' . $criteria['search'] . '%';
                }
                break;
            case 'category':
                $select = 'c.id AS entityId, COALESCE(c.name, \'\') AS name';
                $from = "{$this->categoriesTable} c";
                $entityJoins = '';
                $joinOn = 'filtered.categoryId = c.id';
                $groupBy = 'c.id';
                $entityWhere = 'c.id > 0';

                if (!empty($criteria['categories'])) {
                    $entityWhere .= $this->buildInClause('c.id', 'entityCategory', $criteria['categories'], $params);
                }

                if (!empty($criteria['search'])) {
                    $entityWhere .= ' AND c.name LIKE :entitySearch';
                    $params[':entitySearch'] = '%' . $criteria['search'] . '%';
                }
                break;
            default:
                return null;
        }

        $filteredReviews = "SELECT r.id, r.rating, r.status, r.providerId, r.serviceId, r.categoryId
                FROM {$this->table} r
                LEFT JOIN {$this->appointmentsTable} a ON a.id = r.appointmentId
                WHERE 1 = 1 {$reviewWhere}";

        $averageSql = "AVG(CASE WHEN filtered.status = 'approved' THEN filtered.rating END)";

        $innerSql = "SELECT {$select},
                    {$averageSql} AS averageRating,
                    COUNT(filtered.id) AS reviewCount
                FROM {$from}
                {$entityJoins}
                LEFT JOIN ({$filteredReviews}) AS filtered ON {$joinOn}
                WHERE {$entityWhere}
                GROUP BY {$groupBy}";

        if ($countOnly) {
            return [
                'sql'    => "SELECT COUNT(*) AS count FROM ({$innerSql}) AS aggregates",
                'params' => $params,
            ];
        }

        return [
            'sql'    => $innerSql . " ORDER BY ({$averageSql} IS NULL) ASC, averageRating DESC, reviewCount DESC",
            'params' => $params,
        ];
    }

    private function submittedReviewSql(string $alias = 'r'): string
    {
        $column = $alias === '' ? 'rating' : $alias . '.rating';

        return "{$column} IS NOT NULL AND {$column} > 0";
    }

    /**
     * @param mixed $values
     * @param array<string, mixed> $params
     */
    private function buildInClause(string $column, string $prefix, $values, array &$params): string
    {
        $items = is_array($values) ? $values : explode(',', (string)$values);
        $placeholders = [];

        foreach ($items as $index => $value) {
            $key = ':' . $prefix . $index;
            $placeholders[] = $key;
            $params[$key] = (int)$value;
        }

        if (!$placeholders) {
            return '';
        }

        return ' AND ' . $column . ' IN (' . implode(', ', $placeholders) . ')';
    }

    /**
     * @param array<string, mixed> $criteria
     * @param array<string, mixed> $params
     */
    private function buildAppointmentDateClause(array $criteria, array &$params): string
    {
        $where = '';

        if (empty($criteria['dates']) || !is_array($criteria['dates'])) {
            return $where;
        }

        if (!empty($criteria['dates'][0])) {
            $where .= ' AND a.bookingStart >= :dateFrom';
            $params[':dateFrom'] = DateTimeService::getCustomDateTimeInUtc($criteria['dates'][0] . ' 00:00:00');
        }

        if (!empty($criteria['dates'][1])) {
            $where .= ' AND a.bookingStart <= :dateTo';
            $params[':dateTo'] = DateTimeService::getCustomDateTimeInUtc($criteria['dates'][1] . ' 23:59:59');
        }

        return $where;
    }

    private function buildWhereClause(array $criteria, array &$params, bool $submittedOnly = true, bool $includeDates = true): string
    {
        $where = $submittedOnly ? ' AND ' . $this->submittedReviewSql() : '';

        if (!empty($criteria['statuses'])) {
            $statuses = is_array($criteria['statuses']) ? $criteria['statuses'] : explode(',', $criteria['statuses']);
            $placeholders = [];

            foreach ($statuses as $index => $status) {
                $key = ':status' . $index;
                $placeholders[] = $key;
                $params[$key] = $status;
            }

            $where .= ' AND r.status IN (' . implode(', ', $placeholders) . ')';
        }

        if (!empty($criteria['ratings'])) {
            $ratings = is_array($criteria['ratings']) ? $criteria['ratings'] : explode(',', $criteria['ratings']);
            $placeholders = [];

            foreach ($ratings as $index => $rating) {
                $key = ':rating' . $index;
                $placeholders[] = $key;
                $params[$key] = (int)$rating;
            }

            $where .= ' AND r.rating IN (' . implode(', ', $placeholders) . ')';
        }

        if (!empty($criteria['providers'])) {
            $providers = is_array($criteria['providers']) ? $criteria['providers'] : explode(',', $criteria['providers']);
            $placeholders = [];

            foreach ($providers as $index => $providerId) {
                $key = ':provider' . $index;
                $placeholders[] = $key;
                $params[$key] = (int)$providerId;
            }

            $where .= ' AND r.providerId IN (' . implode(', ', $placeholders) . ')';
        }

        if (!empty($criteria['services'])) {
            $services = is_array($criteria['services']) ? $criteria['services'] : explode(',', $criteria['services']);
            $placeholders = [];

            foreach ($services as $index => $serviceId) {
                $key = ':service' . $index;
                $placeholders[] = $key;
                $params[$key] = (int)$serviceId;
            }

            $where .= ' AND r.serviceId IN (' . implode(', ', $placeholders) . ')';
        }

        if (!empty($criteria['categories'])) {
            $categories = is_array($criteria['categories']) ? $criteria['categories'] : explode(',', $criteria['categories']);
            $placeholders = [];

            foreach ($categories as $index => $categoryId) {
                $key = ':category' . $index;
                $placeholders[] = $key;
                $params[$key] = (int)$categoryId;
            }

            $where .= ' AND r.categoryId IN (' . implode(', ', $placeholders) . ')';
        }

        if (!empty($criteria['customers'])) {
            $customers = is_array($criteria['customers']) ? $criteria['customers'] : explode(',', $criteria['customers']);
            $placeholders = [];

            foreach ($customers as $index => $customerId) {
                $key = ':customer' . $index;
                $placeholders[] = $key;
                $params[$key] = (int)$customerId;
            }

            $where .= ' AND r.customerId IN (' . implode(', ', $placeholders) . ')';
        }

        if ($includeDates) {
            $dateClause = $this->buildAppointmentDateClause($criteria, $params);

            if ($dateClause !== '') {
                $where .= ' AND a.id IS NOT NULL' . $dateClause;
            }
        }

        if (!empty($criteria['search'])) {
            $where .= ' AND (r.review LIKE :search OR cu.firstName LIKE :search'
                . ' OR cu.lastName LIKE :search OR pr.firstName LIKE :search'
                . ' OR pr.lastName LIKE :search OR s.name LIKE :search'
                . ' OR c.name LIKE :search)';
            $params[':search'] = '%' . $criteria['search'] . '%';
        }

        return $where;
    }

    private function buildSearchJoins(array $criteria, array $existingAliases = []): string
    {
        if (empty($criteria['search'])) {
            return '';
        }

        $joins = '';

        if (!in_array('cu', $existingAliases, true)) {
            $joins .= "
                LEFT JOIN {$this->usersTable} cu ON cu.id = r.customerId";
        }

        if (!in_array('pr', $existingAliases, true)) {
            $joins .= "
                LEFT JOIN {$this->usersTable} pr ON pr.id = r.providerId";
        }

        if (!in_array('s', $existingAliases, true)) {
            $joins .= "
                LEFT JOIN {$this->servicesTable} s ON s.id = r.serviceId";
        }

        if (!in_array('c', $existingAliases, true)) {
            $joins .= "
                LEFT JOIN {$this->categoriesTable} c ON c.id = r.categoryId";
        }

        return $joins;
    }

    private function buildOrderClause(array $criteria): string
    {
        $sort = !empty($criteria['sort']) ? $criteria['sort'] : '-created';

        $direction = 'ASC';
        $field = $sort;

        if (strpos($sort, '-') === 0) {
            $direction = 'DESC';
            $field = substr($sort, 1);
        }

        $allowed = [
            'created'      => 'r.created',
            'rating'       => 'r.rating',
            'status'       => 'r.status',
            'customer'     => 'cu.lastName',
            'employee'     => 'pr.lastName',
            'service'      => 's.name',
            'dateTime'     => 'a.bookingStart',
            'bookingStart' => 'a.bookingStart',
        ];

        $column = isset($allowed[$field]) ? $allowed[$field] : 'r.created';

        return "ORDER BY {$column} {$direction}";
    }

    private function formatRows(array $rows): array
    {
        $result = [];

        foreach ($rows as $row) {
            $result[] = [
                'id'                => (int)$row['id'],
                'rating'            => $row['rating'] !== null ? (int)$row['rating'] : null,
                'review'            => $row['review'],
                'status'            => $row['status'],
                'customerBookingId' => (int)$row['customerBookingId'],
                'appointmentId'     => (int)$row['appointmentId'],
                'customerId'        => (int)$row['customerId'],
                'providerId'        => (int)$row['providerId'],
                'serviceId'         => (int)$row['serviceId'],
                'categoryId'        => (int)$row['categoryId'],
                'created'           => DateTimeService::getCustomDateTimeFromUtc($row['created']),
                'customer'          => [
                    'id'        => (int)$row['customerId'],
                    'firstName' => $row['customerFirstName'] ?? '',
                    'lastName'  => $row['customerLastName'] ?? '',
                    'email'     => $row['customerEmail'] ?? '',
                    'phone'     => $row['customerPhone'] ?? '',
                ],
                'provider'          => [
                    'id'               => (int)$row['providerId'],
                    'firstName'        => $row['providerFirstName'] ?? '',
                    'lastName'         => $row['providerLastName'] ?? '',
                    'pictureFullPath'  => $row['providerPictureFullPath'] ?? null,
                ],
                'service'           => [
                    'id'               => (int)$row['serviceId'],
                    'name'             => $row['serviceName'] ?? '',
                    'pictureThumbPath' => $row['servicePictureThumbPath'] ?? null,
                ],
                'category'          => [
                    'id'   => (int)$row['categoryId'],
                    'name' => $row['categoryName'] ?? null,
                ],
                'appointment'       => [
                    'id'           => (int)$row['appointmentId'],
                    'bookingStart' => !empty($row['appointmentBookingStart']) ?
                        DateTimeService::getCustomDateTimeFromUtc($row['appointmentBookingStart']) : null,
                    'bookingEnd'   => !empty($row['appointmentBookingEnd']) ?
                        DateTimeService::getCustomDateTimeFromUtc($row['appointmentBookingEnd']) : null,
                ],
            ];
        }

        return $result;
    }

    /**
     * @throws QueryExecutionException
     */
    public function addPendingReviewToken(array $data): int
    {
        $params = [
            ':rating'            => array_key_exists('rating', $data) && $data['rating'] !== null
                ? (int)$data['rating']
                : null,
            ':review'            => $data['review'],
            ':status'            => $data['status'],
            ':customerBookingId' => (int)$data['customerBookingId'],
            ':appointmentId'     => (int)$data['appointmentId'],
            ':customerId'        => (int)$data['customerId'],
            ':providerId'        => (int)$data['providerId'],
            ':serviceId'         => (int)$data['serviceId'],
            ':categoryId'        => (int)$data['categoryId'],
            ':token'             => $data['token'],
            ':tokenUsed'         => (int)$data['tokenUsed'],
            ':created'           => $data['created'],
        ];

        try {
            $statement = $this->connection->prepare(
                "INSERT INTO {$this->table}
                (`rating`, `review`, `status`, `customerBookingId`, `appointmentId`, `customerId`,
                 `providerId`, `serviceId`, `categoryId`, `token`, `tokenUsed`, `created`)
                VALUES
                (:rating, :review, :status, :customerBookingId, :appointmentId, :customerId,
                 :providerId, :serviceId, :categoryId, :token, :tokenUsed, :created)"
            );

            $statement->execute($params);

            return (int)$this->connection->lastInsertId();
        } catch (\Exception $e) {
            throw new QueryExecutionException('Unable to add review in ' . __CLASS__ . '. ' . $e->getMessage(), $e->getCode(), $e);
        }
    }

    /**
     * A row is created when the rating request is sent, so this is true for a requested review as well as a
     * submitted one - either way the booking must not be sent another request.
     *
     * @throws QueryExecutionException
     */
    public function existsForCustomerBookingId(int $customerBookingId): bool
    {
        try {
            $statement = $this->connection->prepare(
                "SELECT COUNT(id) AS count FROM {$this->table}
                WHERE customerBookingId = :customerBookingId"
            );

            $statement->execute([':customerBookingId' => $customerBookingId]);

            $row = $statement->fetch();

            return $row && (int)$row['count'] > 0;
        } catch (\Exception $e) {
            throw new QueryExecutionException('Unable to check review in ' . __CLASS__ . '. ' . $e->getMessage(), $e->getCode(), $e);
        }
    }

    /**
     * Bookings that already have a review row - requested or submitted, see existsForCustomerBookingId().
     *
     * @param int[] $customerBookingIds
     *
     * @return int[]
     *
     * @throws QueryExecutionException
     */
    public function getExistingCustomerBookingIds(array $customerBookingIds): array
    {
        $customerBookingIds = array_values(array_unique(array_filter(array_map('intval', $customerBookingIds))));

        if (!$customerBookingIds) {
            return [];
        }

        $placeholders = [];
        $params = [];

        foreach ($customerBookingIds as $index => $customerBookingId) {
            $key = ':customerBookingId' . $index;
            $placeholders[] = $key;
            $params[$key] = $customerBookingId;
        }

        try {
            $statement = $this->connection->prepare(
                "SELECT customerBookingId FROM {$this->table}
                WHERE customerBookingId IN (" . implode(', ', $placeholders) . ")"
            );

            $statement->execute($params);

            $ids = [];

            foreach ($statement->fetchAll() as $row) {
                $ids[] = (int)$row['customerBookingId'];
            }

            return $ids;
        } catch (\Exception $e) {
            throw new QueryExecutionException(
                'Unable to check reviews in ' . __CLASS__ . '. ' . $e->getMessage(),
                $e->getCode(),
                $e
            );
        }
    }

    /**
     * @throws QueryExecutionException
     */
    public function getTokenByCustomerBookingId(int $customerBookingId): ?string
    {
        try {
            $statement = $this->connection->prepare(
                "SELECT token FROM {$this->table} WHERE customerBookingId = :customerBookingId LIMIT 1"
            );

            $statement->execute([':customerBookingId' => $customerBookingId]);

            $row = $statement->fetch();

            return $row && !empty($row['token']) ? $row['token'] : null;
        } catch (\Exception $e) {
            throw new QueryExecutionException('Unable to get review token in ' . __CLASS__ . '. ' . $e->getMessage(), $e->getCode(), $e);
        }
    }

    /**
     * @throws QueryExecutionException
     */
    public function getContextByToken(string $token): ?array
    {
        try {
            $statement = $this->connection->prepare(
                "SELECT
                    r.id,
                    r.rating,
                    r.review,
                    r.status,
                    r.tokenUsed,
                    r.customerBookingId,
                    r.appointmentId,
                    r.customerId,
                    r.providerId,
                    r.serviceId,
                    COALESCE(pr.firstName, apr.firstName) AS providerFirstName,
                    COALESCE(pr.lastName, apr.lastName) AS providerLastName,
                    COALESCE(pr.pictureFullPath, apr.pictureFullPath) AS providerPictureFullPath,
                    COALESCE(pr.pictureThumbPath, apr.pictureThumbPath) AS providerPictureThumbPath,
                    COALESCE(s.name, asvc.name) AS serviceName,
                    a.id AS resolvedAppointmentId,
                    a.status AS appointmentStatus,
                    a.bookingStart AS appointmentBookingStart,
                    a.bookingEnd AS appointmentBookingEnd,
                    cb.id AS resolvedCustomerBookingId,
                    cb.status AS bookingStatus
                FROM {$this->table} r
                LEFT JOIN {$this->appointmentsTable} a ON a.id = r.appointmentId
                LEFT JOIN {$this->customerBookingsTable} cb ON cb.id = r.customerBookingId
                LEFT JOIN {$this->usersTable} pr ON pr.id = r.providerId
                LEFT JOIN {$this->usersTable} apr ON apr.id = a.providerId
                LEFT JOIN {$this->servicesTable} s ON s.id = r.serviceId
                LEFT JOIN {$this->servicesTable} asvc ON asvc.id = a.serviceId
                WHERE r.token = :token
                LIMIT 1"
            );

            $statement->execute([':token' => $token]);

            $row = $statement->fetch();

            if (!$row) {
                return null;
            }

            return [
                'id'                      => (int)$row['id'],
                'rating'                  => (int)$row['rating'],
                'review'                  => $row['review'],
                'status'                  => $row['status'],
                'tokenUsed'               => (int)$row['tokenUsed'],
                'customerBookingId'       => (int)$row['customerBookingId'],
                'appointmentId'           => (int)$row['appointmentId'],
                'customerId'              => (int)$row['customerId'],
                'providerId'              => (int)$row['providerId'],
                'serviceId'               => (int)$row['serviceId'],
                'providerFirstName'       => $row['providerFirstName'],
                'providerLastName'        => $row['providerLastName'],
                'providerPictureFullPath' => $row['providerPictureFullPath'],
                'providerPictureThumbPath' => $row['providerPictureThumbPath'],
                'serviceName'             => $row['serviceName'],
                // null when the appointment the token was issued for no longer exists - the review row
                // outlives it, so callers must treat such a token as invalid rather than as available
                'resolvedAppointmentId'    => isset($row['resolvedAppointmentId'])
                    ? (int)$row['resolvedAppointmentId']
                    : null,
                'appointmentStatus'        => $row['appointmentStatus'],
                'appointmentBookingStart'  => $row['appointmentBookingStart'],
                'appointmentBookingEnd'    => $row['appointmentBookingEnd'],
                // null when the booking the token was issued for no longer exists
                'resolvedCustomerBookingId' => isset($row['resolvedCustomerBookingId'])
                    ? (int)$row['resolvedCustomerBookingId']
                    : null,
                'bookingStatus'            => $row['bookingStatus'],
            ];
        } catch (\Exception $e) {
            throw new QueryExecutionException('Unable to get review by token in ' . __CLASS__ . '. ' . $e->getMessage(), $e->getCode(), $e);
        }
    }

    /**
     * @throws QueryExecutionException
     */
    public function submitReviewByToken(string $token, int $rating, ?string $review): bool
    {
        try {
            // Closed status is part of the write, so a cancel between the read and this update cannot save.
            $statement = $this->connection->prepare(
                "UPDATE {$this->table} r
                LEFT JOIN {$this->customerBookingsTable} cb ON cb.id = r.customerBookingId
                LEFT JOIN {$this->appointmentsTable} a ON a.id = r.appointmentId
                SET r.rating = :rating, r.review = :review, r.tokenUsed = 1
                WHERE r.token = :token
                AND r.tokenUsed = 0
                AND (r.rating IS NULL OR r.rating = 0)
                AND cb.id IS NOT NULL
                AND (cb.status IS NULL OR cb.status NOT IN (:statusCanceled, :statusRejected))
                AND (a.status IS NULL OR a.status NOT IN (:statusCanceled, :statusRejected))"
            );

            $statement->execute([
                ':rating'         => $rating,
                ':review'         => $review,
                ':token'          => $token,
                ':statusCanceled' => BookingStatus::CANCELED,
                ':statusRejected' => BookingStatus::REJECTED,
            ]);

            return $statement->rowCount() > 0;
        } catch (\Exception $e) {
            throw new QueryExecutionException('Unable to submit review in ' . __CLASS__ . '. ' . $e->getMessage(), $e->getCode(), $e);
        }
    }
}
