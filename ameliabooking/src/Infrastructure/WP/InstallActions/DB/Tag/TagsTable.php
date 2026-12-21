<?php

namespace AmeliaBooking\Infrastructure\WP\InstallActions\DB\Tag;

use AmeliaBooking\Domain\Common\Exceptions\InvalidArgumentException;
use AmeliaBooking\Domain\ValueObjects\String\Color;
use AmeliaBooking\Domain\ValueObjects\String\Name;
use AmeliaBooking\Infrastructure\WP\InstallActions\DB\AbstractDatabaseTable;

/**
 * Class TagsTable
 *
 * @package AmeliaBooking\Infrastructure\WP\InstallActions\DB\Tag
 */
class TagsTable extends AbstractDatabaseTable
{
    public const TABLE = 'tags';

    /**
     * @return string
     * @throws InvalidArgumentException
     */
    public static function buildTable(): string
    {
        $table = self::getTableName();

        $charsetCollate = self::getCharsetCollate();

        $name = Name::MAX_LENGTH;

        $color = Color::MAX_LENGTH;

        return "CREATE TABLE {$table} (
                   `id` INT(11) NOT NULL AUTO_INCREMENT,
                   `name` varchar({$name}) NOT NULL,
                   `color` varchar({$color}) NULL,
                   `entityType` ENUM('appointment') NOT NULL,
                    PRIMARY KEY (`id`),
                    KEY `entityType` (`entityType`)
                ) {$charsetCollate};";
    }
}
