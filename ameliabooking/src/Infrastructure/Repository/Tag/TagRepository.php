<?php

namespace AmeliaBooking\Infrastructure\Repository\Tag;

use AmeliaBooking\Domain\Collection\Collection;
use AmeliaBooking\Domain\Common\Exceptions\InvalidArgumentException;
use AmeliaBooking\Domain\Entity\Tag\Tag;
use AmeliaBooking\Domain\Factory\Tag\TagFactory;
use AmeliaBooking\Infrastructure\Common\Exceptions\QueryExecutionException;
use AmeliaBooking\Infrastructure\Repository\AbstractRepository;

/**
 * Class TagRepository
 *
 * @package AmeliaBooking\Infrastructure\Repository\Tag
 */
class TagRepository extends AbstractRepository
{
    public const FACTORY = TagFactory::class;

    /**
     * @param Tag $entity
     *
     * @return int
     * @throws QueryExecutionException
     */
    public function add($entity): int
    {
        $data = $entity->toArray();

        $params = [
            ':name'       => $data['name'],
            ':color'      => $data['color'],
            ':entityType' => $data['entityType'],
        ];

        try {
            $statement = $this->connection->prepare(
                "INSERT INTO {$this->table}
                (
                `name`,
                `color`,
                `entityType`
                )
                VALUES (
                :name,
                :color,
                :entityType
                )"
            );

            $statement->execute($params);

            return (int)$this->connection->lastInsertId();
        } catch (\Exception $e) {
            throw new QueryExecutionException('Unable to add data in ' . __CLASS__ . '. ' . $e->getMessage(), $e->getCode(), $e);
        }
    }

    /**
     * Newest tags first, matching the order in which they are added in the admin.
     *
     * @param string $entityType
     *
     * @return Collection
     * @throws InvalidArgumentException
     * @throws QueryExecutionException
     */
    public function getByEntityType(string $entityType): Collection
    {
        try {
            $statement = $this->connection->prepare(
                "SELECT * FROM {$this->table} WHERE entityType = :entityType ORDER BY id DESC"
            );

            $statement->execute([':entityType' => $entityType]);

            $rows = $statement->fetchAll();
        } catch (\Exception $e) {
            throw new QueryExecutionException('Unable to get data from ' . __CLASS__ . '. ' . $e->getMessage(), $e->getCode(), $e);
        }

        $tags = new Collection();

        foreach ($rows as $row) {
            $tags->addItem(TagFactory::create($row), $row['id']);
        }

        return $tags;
    }
}
