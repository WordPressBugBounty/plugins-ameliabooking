<?php

/**
 * @copyright © Melograno Ventures. All rights reserved.
 * @licence   See LICENCE.md for license details.
 */

namespace AmeliaBooking\Domain\Entity\Tag;

use AmeliaBooking\Domain\Entity\Entities;
use AmeliaBooking\Domain\ValueObjects\Number\Integer\Id;
use AmeliaBooking\Domain\ValueObjects\String\Color;
use AmeliaBooking\Domain\ValueObjects\String\EntityType;
use AmeliaBooking\Domain\ValueObjects\String\Name;

/**
 * Class Tag
 *
 * @package AmeliaBooking\Domain\Entity\Tag
 */
class Tag
{
    public const ENTITY_TYPES = [
        Entities::APPOINTMENT,
    ];

    /** @var Id */
    private $id;

    /** @var Name */
    private $name;

    /** @var Color */
    private $color;

    /** @var EntityType */
    private $entityType;

    /**
     * @param mixed $entityType
     *
     * @return bool
     */
    public static function isSupportedEntityType($entityType): bool
    {
        return is_string($entityType) && in_array($entityType, self::ENTITY_TYPES, true);
    }

    /**
     * @return Id|null
     */
    public function getId(): ?Id
    {
        return $this->id;
    }

    /**
     * @param Id $id
     */
    public function setId(Id $id): void
    {
        $this->id = $id;
    }

    /**
     * @return Name|null
     */
    public function getName(): ?Name
    {
        return $this->name;
    }

    /**
     * @param Name $name
     */
    public function setName(Name $name): void
    {
        $this->name = $name;
    }

    /**
     * @return Color|null
     */
    public function getColor(): ?Color
    {
        return $this->color;
    }

    /**
     * @param Color $color
     */
    public function setColor(Color $color): void
    {
        $this->color = $color;
    }

    /**
     * @return EntityType|null
     */
    public function getEntityType(): ?EntityType
    {
        return $this->entityType;
    }

    /**
     * @param EntityType $entityType
     */
    public function setEntityType(EntityType $entityType): void
    {
        $this->entityType = $entityType;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id'         => $this->getId() ? $this->getId()->getValue() : null,
            'name'       => $this->getName() ? $this->getName()->getValue() : null,
            'color'      => $this->getColor() ? $this->getColor()->getValue() : null,
            'entityType' => $this->getEntityType() ? $this->getEntityType()->getValue() : null,
        ];
    }
}
