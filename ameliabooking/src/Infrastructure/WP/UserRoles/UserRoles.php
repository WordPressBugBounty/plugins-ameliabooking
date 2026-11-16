<?php

namespace AmeliaBooking\Infrastructure\WP\UserRoles;

use AmeliaBooking\Domain\Services\Settings\SettingsService;
use AmeliaBooking\Infrastructure\WP\config\Roles;
use AmeliaBooking\Infrastructure\WP\InstallActions\ActivationRolesHook;
use AmeliaBooking\Infrastructure\WP\SettingsService\SettingsStorage;

/**
 * Class UserRoles
 *
 * @package AmeliaBooking\Infrastructure\WP
 */
class UserRoles
{
    /**
     * Capabilities added to the configured roles after those roles first shipped, keyed by the id that is
     * stored once the group has been granted. add_role() only runs for a role that does not exist yet, so a
     * role created by an older version never receives them - but re-adding every configured capability on
     * each activation (which runs on every plugin update) would also hand back whatever an administrator
     * removed on purpose. Each group is therefore granted exactly once.
     */
    private const CAPABILITY_MIGRATIONS = [
        'reviews' => [
            'amelia_read_reviews',
            'amelia_write_reviews',
            'amelia_delete_reviews',
        ],
    ];

    /**
     * @param $roles
     */
    public static function init($roles): void
    {
        /** @var array $roles */
        foreach ($roles as $role) {
            if (!\wp_roles()->is_role($role['name'])) {
                \add_role($role['name'], $role['label'], $role['capabilities']);
            } else {
                self::updateRoleLabel($role['name'], $role['label']);
            }
        }

        self::migrateRoleCapabilities($roles);
    }

    /**
     * Re-apply Amelia role display names (white-label plugin name when enabled).
     */
    public static function syncRoleLabels(): void
    {
        self::syncSuperAdminRoleAvailability();

        $roles = new Roles();

        foreach ($roles() as $role) {
            if (\wp_roles()->is_role($role['name'])) {
                self::updateRoleLabel($role['name'], $role['label']);
            }
        }
    }

    /**
     * Register or remove SuperAdmin based on Elite (Developer) licence.
     */
    public static function syncSuperAdminRoleAvailability()
    {
        if (SuperAdminRoleService::isAvailable()) {
            if (!\wp_roles()->is_role(SuperAdminRoleService::ROLE)) {
                ActivationRolesHook::init();
            }

            return;
        }

        // Strip the role from users before removing the role definition so
        // usermeta does not resurrect SuperAdmin when Elite is re-enabled.
        if (\wp_roles()->is_role(SuperAdminRoleService::ROLE)) {
            foreach (\get_users(['role' => SuperAdminRoleService::ROLE]) as $user) {
                $user->remove_role(SuperAdminRoleService::ROLE);
            }

            \remove_role(SuperAdminRoleService::ROLE);
        }
    }

    /**
     * Hide SuperAdmin from WP role dropdowns when the licence is not Elite.
     *
     * @param array $roles
     *
     * @return array
     */
    public static function filterEditableRoles($roles)
    {
        if (!SuperAdminRoleService::isAvailable()) {
            unset($roles[SuperAdminRoleService::ROLE]);
        }

        return $roles;
    }

    /**
     * Grants each not yet applied CAPABILITY_MIGRATIONS group to the roles whose configuration enables it.
     *
     * @param array $roles
     */
    private static function migrateRoleCapabilities(array $roles): void
    {
        $settingsService = new SettingsService(new SettingsStorage());

        $applied = (array)$settingsService->getSetting('migrations', 'roleCapabilities');

        $pending = array_diff_key(self::CAPABILITY_MIGRATIONS, array_flip($applied));

        if (!$pending) {
            return;
        }

        foreach ($roles as $role) {
            $wpRole = \get_role($role['name']);

            if ($wpRole === null) {
                continue;
            }

            foreach ($pending as $capabilities) {
                foreach ($capabilities as $capability) {
                    if (!empty($role['capabilities'][$capability])) {
                        $wpRole->add_cap($capability);
                    }
                }
            }
        }

        $settingsService->setSetting(
            'migrations',
            'roleCapabilities',
            array_merge($applied, array_keys($pending))
        );
    }

    /**
     * @param string $roleName
     * @param string $roleLabel
     */
    private static function updateRoleLabel($roleName, $roleLabel)
    {
        $wpRoles = \wp_roles();

        if (
            !isset($wpRoles->roles[$roleName]['name']) ||
            $wpRoles->roles[$roleName]['name'] === $roleLabel
        ) {
            return;
        }

        $wpRoles->roles[$roleName]['name'] = $roleLabel;
        $wpRoles->role_names[$roleName] = $roleLabel;

        if ($wpRoles->use_db) {
            \update_option($wpRoles->role_key, $wpRoles->roles);
        }
    }

    /**
     * Return the current user amelia role
     *
     * @param $wpUser
     * @return string|null
     */
    public static function getUserAmeliaRole($wpUser)
    {
        if (
            in_array('administrator', $wpUser->roles, true) ||
            \is_super_admin($wpUser->ID) ||
            (
                SuperAdminRoleService::isAvailable() &&
                in_array(SuperAdminRoleService::ROLE, (array)$wpUser->roles, true)
            )
        ) {
            return 'admin';
        }

        if (in_array('wpamelia-manager', $wpUser->roles, true)) {
            return 'manager';
        }

        if (in_array('wpamelia-provider', $wpUser->roles, true)) {
            return 'provider';
        }

        if (in_array('wpamelia-customer', $wpUser->roles, true)) {
            return 'customer';
        }

        return null;
    }
}
