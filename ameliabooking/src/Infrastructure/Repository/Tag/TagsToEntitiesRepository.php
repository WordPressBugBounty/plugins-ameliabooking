<?php

namespace AmeliaBooking\Infrastructure\Repository\Tag;

use AmeliaBooking\Infrastructure\Common\Exceptions\QueryExecutionException;
use AmeliaBooking\Infrastructure\Repository\AbstractRepository;

/**
 * Class TagsToEntitiesRepository
 *
 * Tag to entity links. Links of a deleted tag are removed with deleteByEntityId() by 'tagId'.
 *
 * @package AmeliaBooking\Infrastructure\Repository\Tag
 */
class TagsToEntitiesRepository extends AbstractRepository
{
    /**
     * @param int[]  $entityIds
     * @param string $entityType
     *
     * @return array<int, int[]> tag ids keyed by entity id, entities without tags are left out
     * @throws QueryExecutionException
     */
    public function getTagIdsByEntityIds(array $entityIds, string $entityType): array
    {
        if (!$entityIds) {
            return [];
        }

        $params = [':entityType' => $entityType];

        $entityParams = [];

        foreach (array_values($entityIds) as $index => $entityId) {
            $entityParams[] = ':entityId' . $index;

            $params[':entityId' . $index] = (int)$entityId;
        }

        $where = implode(', ', $entityParams);

        try {
            $statement = $this->connection->prepare(
                "SELECT entityId, tagId FROM {$this->table}
                WHERE entityType = :entityType AND entityId IN ({$where}) ORDER BY id"
            );

            $statement->execute($params);

            $rows = $statement->fetchAll();
        } catch (\Exception $e) {
            throw new QueryExecutionException('Unable to get data from ' . __CLASS__ . '. ' . $e->getMessage(), $e->getCode(), $e);
        }

        $result = [];

        foreach ($rows as $row) {
            $result[(int)$row['entityId']][] = (int)$row['tagId'];
        }

        return $result;
    }

    /**
     * Replaces the entity's tags with the given ones.
     *
     * @param int    $entityId
     * @param string $entityType
     * @param int[]  $tagIds
     *
     * @throws QueryExecutionException
     */
    public function setForEntity(int $entityId, string $entityType, array $tagIds): void
    {
        $this->deleteByEntity($entityId, $entityType);

        try {
            $statement = $this->connection->prepare(
                "INSERT INTO {$this->table}
                (
                `tagId`,
                `entityId`,
                `entityType`
                )
                VALUES (
                :tagId,
                :entityId,
                :entityType
                )"
            );

            foreach ($tagIds as $tagId) {
                $statement->execute(
                    [
                        ':tagId'      => (int)$tagId,
                        ':entityId'   => $entityId,
                        ':entityType' => $entityType,
                    ]
                );
            }
        } catch (\Exception $e) {
            throw new QueryExecutionException('Unable to add data in ' . __CLASS__ . '. ' . $e->getMessage(), $e->getCode(), $e);
        }
    }

    /**
     * @param int    $entityId
     * @param string $entityType
     *
     * @throws QueryExecutionException
     */
    public function deleteByEntity(int $entityId, string $entityType): void
    {
        try {
            $statement = $this->connection->prepare(
                "DELETE FROM {$this->table} WHERE entityId = :entityId AND entityType = :entityType"
            );

            $statement->execute(
                [
                    ':entityId'   => $entityId,
                    ':entityType' => $entityType,
                ]
            );
        } catch (\Exception $e) {
            throw new QueryExecutionException('Unable to delete data from ' . __CLASS__ . '. ' . $e->getMessage(), $e->getCode(), $e);
        }
    }

    /**
     * Links already present on the target entity are skipped.
     *
     * @param int    $fromEntityId
     * @param int    $toEntityId
     * @param string $entityType
     *
     * @throws QueryExecutionException
     */
    public function copy(int $fromEntityId, int $toEntityId, string $entityType): void
    {
        try {
            $statement = $this->connection->prepare(
                "INSERT IGNORE INTO {$this->table} (`tagId`, `entityId`, `entityType`)
                SELECT tagId, :toEntityId, entityType FROM {$this->table}
                WHERE entityId = :fromEntityId AND entityType = :entityType"
            );

            $statement->execute(
                [
                    ':toEntityId'   => $toEntityId,
                    ':fromEntityId' => $fromEntityId,
                    ':entityType'   => $entityType,
                ]
            );
        } catch (\Exception $e) {
            throw new QueryExecutionException('Unable to add data in ' . __CLASS__ . '. ' . $e->getMessage(), $e->getCode(), $e);
        }
    }
}
