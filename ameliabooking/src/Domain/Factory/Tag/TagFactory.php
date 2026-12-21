<?php

/**
 * @copyright © Melograno Ventures. All rights reserved.
 * @licence   See LICENCE.md for license details.
 */

namespace AmeliaBooking\Domain\Factory\Tag;

use AmeliaBooking\Domain\Common\Exceptions\InvalidArgumentException;
use AmeliaBooking\Domain\Entity\Tag\Tag;
use AmeliaBooking\Domain\ValueObjects\Number\Integer\Id;
use AmeliaBooking\Domain\ValueObjects\String\Color;
use AmeliaBooking\Domain\ValueObjects\String\EntityType;
use AmeliaBooking\Domain\ValueObjects\String\Name;

/**
 * Class TagFactory
 *
 * @package AmeliaBooking\Domain\Factory\Tag
 */
class TagFactory
{
    /**
     * @param array<string, mixed> $data
     *
     * @return Tag
     * @throws InvalidArgumentException
     */
    public static function create($data): Tag
    {
        $tag = new Tag();

        if (!empty($data['id'])) {
            $tag->setId(new Id($data['id']));
        }

        if (isset($data['name'])) {
            $tag->setName(new Name($data['name']));
        }

        if (!empty($data['color'])) {
            $tag->setColor(new Color($data['color']));
        }

        if (!empty($data['entityType'])) {
            $tag->setEntityType(new EntityType($data['entityType']));
        }

        return $tag;
    }
}
