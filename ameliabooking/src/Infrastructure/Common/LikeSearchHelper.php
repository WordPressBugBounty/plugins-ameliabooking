<?php

/**
 * @copyright © Melograno Ventures. All rights reserved.
 * @licence   See LICENCE.md for license details.
 */

namespace AmeliaBooking\Infrastructure\Common;

/**
 * Escapes user input for SQL LIKE patterns (MySQL default ESCAPE is backslash).
 */
class LikeSearchHelper
{
    public static function escape(string $value): string
    {
        return addcslashes($value, '\\%_');
    }

    public static function contains(string $value): string
    {
        return '%' . self::escape($value) . '%';
    }
}
