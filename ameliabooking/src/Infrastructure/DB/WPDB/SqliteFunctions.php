<?php

namespace AmeliaBooking\Infrastructure\DB\WPDB;

use DateTime;
use PDO;

/**
 * MySQL functions used by Amelia queries that the SQLite Database Integration (used by WordPress Playground)
 * does not translate. They are registered as SQLite user-defined functions on the underlying PDO connection.
 *
 * @package AmeliaBooking\Infrastructure\DB\WPDB
 */
class SqliteFunctions
{
    /** MySQL date format specifiers mapped to PHP DateTime::createFromFormat() characters */
    private const FORMAT_MAP = [
        '%Y' => 'Y',
        '%y' => 'y',
        '%m' => 'm',
        '%c' => 'n',
        '%d' => 'd',
        '%e' => 'j',
        '%M' => 'F',
        '%b' => 'M',
        '%H' => 'H',
        '%k' => 'G',
        '%h' => 'h',
        '%I' => 'h',
        '%l' => 'g',
        '%i' => 'i',
        '%s' => 's',
        '%S' => 's',
        '%p' => 'A',
        '%T' => 'H:i:s',
        '%%' => '%',
    ];

    /**
     * Registers the functions when WordPress runs on the SQLite Database Integration, otherwise does nothing.
     *
     * @param \wpdb $wpdb
     */
    public static function register($wpdb): void
    {
        $pdo = self::getSqlitePdo($wpdb);

        if (!$pdo) {
            return;
        }

        if (method_exists($pdo, 'createFunction')) {
            $pdo->createFunction('STR_TO_DATE', [self::class, 'strToDate'], 2);
        } else {
            $pdo->sqliteCreateFunction('STR_TO_DATE', [self::class, 'strToDate'], 2);
        }
    }

    /**
     * MySQL STR_TO_DATE(). Returns the value in MySQL DATETIME, DATE or TIME text form, or null if it does not match.
     *
     * @param mixed $value
     * @param mixed $format
     */
    public static function strToDate($value, $format): ?string
    {
        if ($value === null || $format === null) {
            return null;
        }

        $format = (string)$format;

        $phpFormat = preg_replace_callback(
            '/%.|[a-zA-Z\\\\]/',
            function ($match) {
                if ($match[0][0] === '%') {
                    return self::FORMAT_MAP[$match[0]] ?? $match[0];
                }

                // Escape literal characters that DateTime would treat as format characters
                return '\\' . $match[0];
            },
            $format
        );

        $dateTime = DateTime::createFromFormat('!' . $phpFormat, (string)$value);

        $errors = DateTime::getLastErrors();

        if ($dateTime === false || ($errors && ($errors['warning_count'] || $errors['error_count']))) {
            return null;
        }

        $hasDate = (bool)preg_match('/%[YymcdeMb]/', $format);
        $hasTime = (bool)preg_match('/%[HkhIlisSpT]/', $format);

        if ($hasDate && $hasTime) {
            return $dateTime->format('Y-m-d H:i:s');
        }

        return $hasTime ? $dateTime->format('H:i:s') : $dateTime->format('Y-m-d');
    }

    /**
     * @param \wpdb $wpdb
     */
    private static function getSqlitePdo($wpdb): ?PDO
    {
        // The SQLite Database Integration replaces wpdb only when DB_ENGINE is 'sqlite'
        if (!defined('DB_ENGINE') || constant('DB_ENGINE') !== 'sqlite') {
            return null;
        }

        $driver = method_exists($wpdb, 'get_driver') ? $wpdb->get_driver() : null;

        if ($driver && method_exists($driver, 'get_sqlite_pdo')) {
            return $driver->get_sqlite_pdo();
        }

        // Older versions of the SQLite Database Integration expose the connection only through this global
        return isset($GLOBALS['@pdo']) && $GLOBALS['@pdo'] instanceof PDO ? $GLOBALS['@pdo'] : null;
    }
}
