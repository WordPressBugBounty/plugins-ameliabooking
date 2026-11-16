<?php

/**
 * @copyright © Melograno Ventures. All rights reserved.
 * @licence   See LICENCE.md for license details.
 */

namespace AmeliaBooking\Infrastructure\WP\MCP;

use WP\MCP\Core\McpAdapter;

/**
 * Class AmeliaMcpBootstrap
 *
 * @package AmeliaBooking\Infrastructure\WP\MCP
 */
class AmeliaMcpBootstrap
{
    public static function init(): void
    {
        if (self::isAbilitiesApiAvailable() && class_exists(McpAdapter::class)) {
            McpAdapter::instance();

            add_action('mcp_adapter_init', array(AmeliaMcpServerRegistrar::class, 'init'));
            add_action(
                'wp_abilities_api_categories_init',
                array(AmeliaAbilitiesRegistrar::class, 'registerCategories')
            );
            add_action('wp_abilities_api_init', array(AmeliaAbilitiesRegistrar::class, 'registerAbilities'));

            return;
        }

        if (!self::isAbilitiesApiAvailable()) {
            add_action('admin_notices', array(self::class, 'renderUnavailableNotice'));
        }
    }

    public static function isAbilitiesApiAvailable(): bool
    {
        return class_exists('WP_Ability');
    }

    public static function renderUnavailableNotice(): void
    {
        if (!current_user_can('activate_plugins')) {
            return;
        }

        if (self::isAbilitiesApiAvailable()) {
            return;
        }

        printf(
            '<div class="notice notice-warning"><p><strong>%s</strong> %s</p></div>',
            esc_html__('Amelia:', 'wpamelia'),
            esc_html__(
                'AI and MCP features require WordPress 6.9 or newer. Update WordPress to enable them. The rest of Amelia continues to work.',
                'wpamelia'
            )
        );
    }
}
