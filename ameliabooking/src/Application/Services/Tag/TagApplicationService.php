<?php

namespace AmeliaBooking\Application\Services\Tag;

use AmeliaBooking\Domain\Collection\Collection;
use AmeliaBooking\Domain\Common\Exceptions\InvalidArgumentException;
use AmeliaBooking\Domain\Entity\Tag\Tag;
use AmeliaBooking\Domain\Factory\Tag\TagFactory;
use AmeliaBooking\Domain\ValueObjects\String\Color;
use AmeliaBooking\Domain\ValueObjects\String\Name;
use AmeliaBooking\Infrastructure\Common\Container;
use AmeliaBooking\Infrastructure\Common\Exceptions\QueryExecutionException;
use AmeliaBooking\Infrastructure\Repository\Tag\TagRepository;
use AmeliaBooking\Infrastructure\Repository\Tag\TagsToEntitiesRepository;
use AmeliaBooking\Infrastructure\WP\Translations\LiteBackendStrings;

/**
 * Class TagApplicationService
 *
 * The link table can hold several tags per entity, but an entity gets one tag.
 *
 * @package AmeliaBooking\Application\Services\Tag
 */
class TagApplicationService
{
    /** @var Container */
    private $container;

    /**
     * @param Container $container
     */
    public function __construct(Container $container)
    {
        $this->container = $container;
    }

    /**
     * @param int[]  $entityIds
     * @param string $entityType
     *
     * @return array<int, array<int, array<string, mixed>>> tags (as arrays) keyed by entity id,
     *                                                       entities without tags are left out
     * @throws InvalidArgumentException
     * @throws QueryExecutionException
     */
    public function getForEntities(array $entityIds, string $entityType): array
    {
        /** @var TagsToEntitiesRepository $tagsToEntitiesRepository */
        $tagsToEntitiesRepository = $this->container->get('domain.tagsToEntities.repository');

        $tagIdsByEntity = $tagsToEntitiesRepository->getTagIdsByEntityIds($entityIds, $entityType);

        if (!$tagIdsByEntity) {
            return [];
        }

        /** @var TagRepository $tagRepository */
        $tagRepository = $this->container->get('domain.tag.repository');

        /** @var Collection $tags */
        $tags = $tagRepository->getByEntityType($entityType);

        $result = [];

        foreach ($tagIdsByEntity as $entityId => $tagIds) {
            foreach ($tagIds as $tagId) {
                if ($tags->keyExists($tagId)) {
                    $result[$entityId][] = $tags->getItem($tagId)->toArray();
                }
            }
        }

        return $result;
    }

    /**
     * Returns the first of the given ids that belongs to an existing tag of the entity type. Ids that are not
     * whole numbers (e.g. "5oops") are skipped, they never select a tag.
     *
     * @param array<mixed> $tagIds
     * @param string       $entityType
     *
     * @return int|null null when none of the ids is valid
     * @throws InvalidArgumentException
     * @throws QueryExecutionException
     */
    public function resolveTagId(array $tagIds, string $entityType): ?int
    {
        if (!$tagIds) {
            return null;
        }

        /** @var TagRepository $tagRepository */
        $tagRepository = $this->container->get('domain.tag.repository');

        /** @var Collection $tags */
        $tags = $tagRepository->getByEntityType($entityType);

        foreach ($tagIds as $tagId) {
            if ($this->isWellFormedId($tagId) && $tags->keyExists((int)$tagId)) {
                return (int)$tagId;
            }
        }

        return null;
    }

    /**
     * Replaces the entity's tag, null clears it.
     *
     * @param int      $entityId
     * @param string   $entityType
     * @param int|null $tagId
     *
     * @throws QueryExecutionException
     */
    public function setForEntity(int $entityId, string $entityType, ?int $tagId): void
    {
        /** @var TagsToEntitiesRepository $tagsToEntitiesRepository */
        $tagsToEntitiesRepository = $this->container->get('domain.tagsToEntities.repository');

        $tagsToEntitiesRepository->setForEntity($entityId, $entityType, $tagId ? [$tagId] : []);
    }

    /**
     * @param int    $fromEntityId
     * @param int    $toEntityId
     * @param string $entityType
     *
     * @throws QueryExecutionException
     */
    public function copyToEntity(int $fromEntityId, int $toEntityId, string $entityType): void
    {
        /** @var TagsToEntitiesRepository $tagsToEntitiesRepository */
        $tagsToEntitiesRepository = $this->container->get('domain.tagsToEntities.repository');

        $tagsToEntitiesRepository->copy($fromEntityId, $toEntityId, $entityType);
    }

    /**
     * Tags of the entity type missing from the incoming list are deleted (and unassigned from their entities),
     * tags without an id are created, and existing tags get their name and color updated when they changed.
     *
     * @param array<int, array<string, mixed>> $incomingTags
     * @param string                           $entityType
     *
     * @throws InvalidArgumentException
     * @throws QueryExecutionException
     */
    public function save(array $incomingTags, string $entityType): void
    {
        /** @var TagRepository $tagRepository */
        $tagRepository = $this->container->get('domain.tag.repository');

        /** @var TagsToEntitiesRepository $tagsToEntitiesRepository */
        $tagsToEntitiesRepository = $this->container->get('domain.tagsToEntities.repository');

        $incomingIds = array_map('intval', array_filter(array_column($incomingTags, 'id')));

        /** @var Collection $currentTags */
        $currentTags = $tagRepository->getByEntityType($entityType);

        /** @var Tag[] $keptTags */
        $keptTags = [];

        $deletedIds = [];

        /** @var Tag $currentTag */
        foreach ($currentTags->getItems() as $currentTag) {
            $currentId = $currentTag->getId()->getValue();

            if (!in_array($currentId, $incomingIds, true)) {
                $deletedIds[] = $currentId;

                continue;
            }

            $keptTags[$currentId] = $currentTag;
        }

        /** @var array<int, array<string, string>> $updatedFields */
        $updatedFields = [];

        /** @var Tag[] $newTags */
        $newTags = [];

        foreach (array_reverse($incomingTags) as $tag) {
            $keptTag = !empty($tag['id']) ? ($keptTags[(int)$tag['id']] ?? null) : null;

            $currentColor = $keptTag && $keptTag->getColor() ? $keptTag->getColor()->getValue() : null;

            $color = $tag['color'] ?? null;

            $hasNewColor = $color !== null && $color !== '' && $color !== $currentColor;

            if ($hasNewColor) {
                $this->validateColor($color);
            }

            $name = isset($tag['name']) && is_scalar($tag['name']) ? trim((string)$tag['name']) : '';

            if ($name === '') {
                continue;
            }

            if (!empty($tag['id'])) {
                if (!$keptTag) {
                    continue;
                }

                $id = $keptTag->getId()->getValue();

                $fields = [];

                if ($keptTag->getName()->getValue() !== $name) {
                    $this->validateName($name);

                    $fields['name'] = (new Name($name))->getValue();
                }

                if ($hasNewColor) {
                    $fields['color'] = (new Color($color))->getValue();
                }

                $updatedFields[$id] = $fields;

                continue;
            }

            $this->validateName($name);

            $newTags[] = TagFactory::create(
                [
                    'name'       => $name,
                    'color'      => $hasNewColor ? $color : '#1a84ee',
                    'entityType' => $entityType,
                ]
            );
        }

        $tagRepository->beginTransaction();

        try {
            foreach ($deletedIds as $deletedId) {
                $tagsToEntitiesRepository->deleteByEntityId($deletedId, 'tagId');

                $tagRepository->delete($deletedId);
            }

            foreach ($updatedFields as $id => $fields) {
                $tagRepository->updateFieldsById($id, $fields);
            }

            foreach ($newTags as $newTag) {
                $tagRepository->add($newTag);
            }
        } catch (QueryExecutionException $e) {
            $tagRepository->rollback();

            throw $e;
        }

        $tagRepository->commit();
    }

    /**
     * @throws InvalidArgumentException
     */
    private function validateName(string $name): void
    {
        if (strlen($name) > Name::MAX_LENGTH) {
            throw new InvalidArgumentException(LiteBackendStrings::get('red_tag_name_too_long'));
        }
    }

    /**
     * @param mixed $color
     *
     * @throws InvalidArgumentException
     */
    private function validateColor($color): void
    {
        if (!is_string($color) || !preg_match('/^#(?:[0-9a-f]{3}|[0-9a-f]{6})\z/i', $color)) {
            throw new InvalidArgumentException(LiteBackendStrings::get('red_tag_color_invalid'));
        }
    }

    /**
     * @param mixed $id
     *
     * @return bool true for a positive int or a string of digits
     */
    private function isWellFormedId($id): bool
    {
        if (is_int($id)) {
            return $id > 0;
        }

        return is_string($id) && ctype_digit($id) && (int)$id > 0;
    }
}
