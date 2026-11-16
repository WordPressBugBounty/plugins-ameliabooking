<?php

/**
 * @copyright © Melograno Ventures. All rights reserved.
 * @licence   See LICENCE.md for license details.
 */

namespace AmeliaBooking\Infrastructure\WP\InstallActions\DB\Review;

use AmeliaBooking\Domain\Common\Exceptions\InvalidArgumentException;
use AmeliaBooking\Infrastructure\WP\InstallActions\DB\AbstractDatabaseTable;

/**
 * Class ReviewsTable
 *
 * @package AmeliaBooking\Infrastructure\WP\InstallActions\DB\Review
 */
class ReviewsTable extends AbstractDatabaseTable
{
    public const TABLE = 'reviews';

    /**
     * @throws InvalidArgumentException
     */
    public static function buildTable(): string
    {
        $table = self::getTableName();

        $charsetCollate = self::getCharsetCollate();

        return "CREATE TABLE {$table} (
                   `id` int(11) NOT NULL AUTO_INCREMENT,
                   `rating` tinyint(1) NULL,
                   `review` text NULL,
                   `status` ENUM('pending', 'approved', 'rejected') NOT NULL DEFAULT 'pending',
                   `customerBookingId` int(11) NOT NULL,
                   `appointmentId` int(11) NOT NULL,
                   `customerId` int(11) NOT NULL,
                   `providerId` int(11) NOT NULL,
                   `serviceId` int(11) NOT NULL,
                   `categoryId` int(11) NOT NULL DEFAULT 0,
                   `token` varchar(64) NULL,
                   `tokenUsed` tinyint(1) NOT NULL DEFAULT 0,
                   `created` datetime NOT NULL,
                    PRIMARY KEY (`id`),
                    KEY `status` (`status`),
                    KEY `rating` (`rating`),
                    KEY `providerId` (`providerId`),
                    KEY `serviceId` (`serviceId`),
                    KEY `categoryId` (`categoryId`),
                    KEY `customerId` (`customerId`),
                    KEY `appointmentId` (`appointmentId`),
                    UNIQUE KEY `customerBookingId` (`customerBookingId`),
                    UNIQUE KEY `token` (`token`)
                ) {$charsetCollate};";
    }
}
