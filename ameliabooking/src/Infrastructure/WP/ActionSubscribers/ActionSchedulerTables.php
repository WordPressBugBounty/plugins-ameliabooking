<?php

/**
 * @copyright © Melograno Ventures. All rights reserved.
 * @licence   See LICENCE.md for license details.
 */

namespace AmeliaBooking\Infrastructure\WP\ActionSubscribers;

/**
 * Deleting another plugin that bundles Action Scheduler can drop its tables and leave the schema
 * options. Those options make the library skip creating tables, so a missing table clears the option
 * that covers it. Startup then registers that schema and creates the table before the first query.
 *
 * Class ActionSchedulerTables
 *
 * @package AmeliaBooking\Infrastructure\WP\ActionSubscribers
 */
class ActionSchedulerTables
{
    private const STORE_SCHEMA = 'schema-ActionScheduler_StoreSchema';

    private const LOGGER_SCHEMA = 'schema-ActionScheduler_LoggerSchema';

    /**
     * @return bool
     */
    public static function repair(): bool
    {
        $storeSchema = get_option(self::STORE_SCHEMA);
        $loggerSchema = get_option(self::LOGGER_SCHEMA);

        if (!$storeSchema && !$loggerSchema) {
            return true;
        }

        $present = self::presentTables();
        $storeMissing = $storeSchema && self::missing(
            ['actionscheduler_actions', 'actionscheduler_claims', 'actionscheduler_groups'],
            $present
        );

        if ($storeMissing) {
            delete_option(self::STORE_SCHEMA);
            delete_option('amelia_action_scheduler_tables_verified');
        }

        if ($loggerSchema && self::missing(['actionscheduler_logs'], $present)) {
            delete_option(self::LOGGER_SCHEMA);
        }

        return true;
    }

    /**
     * @return array<string, bool>
     */
    private static function presentTables(): array
    {
        global $wpdb;

        $found = $wpdb->get_col(
            $wpdb->prepare(
                'SHOW TABLES LIKE %s',
                $wpdb->esc_like($wpdb->prefix . 'actionscheduler_') . '%'
            )
        );

        $present = [];

        foreach (is_array($found) ? $found : [] as $table) {
            $present[$table] = true;
        }

        return $present;
    }

    /**
     * @param string[]             $tables
     * @param array<string, bool>  $present
     *
     * @return bool
     */
    private static function missing(array $tables, array $present): bool
    {
        global $wpdb;

        foreach ($tables as $table) {
            if (!isset($present[$wpdb->prefix . $table])) {
                return true;
            }
        }

        return false;
    }
}
