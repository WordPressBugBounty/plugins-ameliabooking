<?php

namespace AmeliaBooking\Infrastructure\WP\InstallActions\DB\Tag;

use AmeliaBooking\Domain\Common\Exceptions\InvalidArgumentException;
use AmeliaBooking\Infrastructure\WP\InstallActions\DB\AbstractDatabaseTable;

/**
 * Class TagsToEntitiesTable
 *
 * @package AmeliaBooking\Infrastructure\WP\InstallActions\DB\Tag
 */
class TagsToEntitiesTable extends AbstractDatabaseTable
{
    public const TABLE = 'tags_to_entities';

    /**
     * @return string
     * @throws InvalidArgumentException
     */
    public static function buildTable(): string
    {
        $table = self::getTableName();

        $charsetCollate = self::getCharsetCollate();

        return "CREATE TABLE {$table} (
                   `id` INT(11) NOT NULL AUTO_INCREMENT,
                   `tagId` INT(11) NOT NULL,
                   `entityId` INT(11) NOT NULL,
                   `entityType` ENUM('appointment') NOT NULL,
                    PRIMARY KEY (`id`),
                    UNIQUE KEY `entityTag` (`entityType`, `entityId`, `tagId`),
                    KEY `tagId` (`tagId`)
                ) {$charsetCollate};";
    }
}
