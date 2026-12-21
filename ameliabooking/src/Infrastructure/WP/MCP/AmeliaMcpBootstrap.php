<?php

/**
 * @copyright © Melograno Ventures. All rights reserved.
 * @licence   See LICENCE.md for license details.
 */

declare(strict_types=1);

namespace AmeliaBooking\Infrastructure\WP\MCP;

use AmeliaBooking\Infrastructure\WP\MCP\Abilities\AbstractAmeliaAbility;
use AmeliaBooking\Infrastructure\WP\MCP\Support\AbilitiesRestInputNormalizer;
use AmeliaBooking\Infrastructure\WP\MCP\Support\McpApplicationInvoker;
use ReflectionMethod;
use Throwable;
use WP\MCP\Core\McpAdapter;

/**
 * Class AmeliaMcpBootstrap
 *
 * @package AmeliaBooking\Infrastructure\WP\MCP
 */
class AmeliaMcpBootstrap
{
    /**
     * Runs while the plugin file is being included, so it must not load any WP\MCP class.
     *
     * Amelia bundles wordpress/mcp-adapter. Loading that copy here, before the official MCP Adapter
     * plugin has been included, makes the official plugin report "Another version of MCP Adapter is
     * already loaded" and leaves the site on the bundled version. The adapter is set up in boot(),
     * once every plugin has registered its autoloader.
     */
    public static function init(): void
    {
        if (!self::isAbilitiesApiAvailable()) {
            add_action('admin_notices', array(self::class, 'renderUnavailableNotice'));

            return;
        }

        // The plugin file can be included after plugins_loaded (e.g. during activation).
        if (did_action('plugins_loaded')) {
            self::boot();

            return;
        }

        add_action('plugins_loaded', array(self::class, 'boot'));
    }

    /**
     * Sets up the MCP adapter and the Amelia hooks on it. Uses the official MCP Adapter plugin's copy
     * of the adapter when that plugin is active, and the bundled copy otherwise.
     */
    public static function boot(): void
    {
        if (!class_exists(McpAdapter::class)) {
            return;
        }

        McpAdapter::instance();
        AmeliaMcpOAuthBridge::init();

        add_action('rest_api_init', array(AmeliaMcpConnectionController::class, 'registerRoutes'));
        add_filter('rest_pre_dispatch', array(AbilitiesRestInputNormalizer::class, 'normalize'), 10, 3);
        add_action('set_current_user', array(McpApplicationInvoker::class, 'resetContainer'));
        add_action('switch_blog', array(McpApplicationInvoker::class, 'resetContainer'));
        add_action('mcp_adapter_init', array(AmeliaMcpServerRegistrar::class, 'init'));
        add_action(
            'wp_abilities_api_categories_init',
            array(AmeliaAbilitiesRegistrar::class, 'registerCategories')
        );
        add_action('wp_abilities_api_init', array(AmeliaAbilitiesRegistrar::class, 'registerAbilities'));
    }

    public static function isAbilitiesApiAvailable(): bool
    {
        return class_exists('WP_Ability');
    }

    /**
     * Whether Angie's native WP Abilities bridge can actually serve Amelia tools to the current user.
     *
     * The Angie module class being loadable is not enough: the module must also report itself active
     * (Elementor-style `Module::is_active()`, when Angie provides it), and the bridge only sees abilities
     * that are registered in an Amelia category, exposed over REST, and allowed for the current user.
     * When any of that is missing, the admin keeps the local JS MCP server so Angie does not lose the
     * Amelia tools. Sites can override the result with the `amelia_angie_native_abilities_ready` filter.
     */
    public static function isNativeAngieBridgeReady(): bool
    {
        $ready = self::isAngieAbilitiesModuleActive() && self::hasPermittedRestAbility();

        return (bool) apply_filters('amelia_angie_native_abilities_ready', $ready);
    }

    private static function isAngieAbilitiesModuleActive(): bool
    {
        $moduleClass = '\Angie\Modules\WpAbilities\Module';

        if (!class_exists($moduleClass)) {
            return false;
        }

        try {
            // @phpstan-ignore function.impossibleType (Angie is not loaded during analysis)
            if (method_exists($moduleClass, 'is_active')) {
                $method = new ReflectionMethod($moduleClass, 'is_active');

                if (!$method->isStatic() || $method->getNumberOfRequiredParameters() > 0) {
                    // Unknown contract: do not guess, keep the local JS server.
                    return false;
                }

                return (bool) $method->invoke(null);
            }
        } catch (Throwable $e) {
            return false;
        }

        return true;
    }

    private static function hasPermittedRestAbility(): bool
    {
        if (!function_exists('wp_get_abilities')) {
            return false;
        }

        $categories = array(AbstractAmeliaAbility::CATEGORY_READ, AbstractAmeliaAbility::CATEGORY_WRITE);

        try {
            foreach ((array) wp_get_abilities() as $ability) {
                if (
                    !is_object($ability)
                    || !method_exists($ability, 'get_category')
                    || !method_exists($ability, 'get_meta')
                    || !method_exists($ability, 'check_permissions')
                ) {
                    continue;
                }

                if (!in_array($ability->get_category(), $categories, true)) {
                    continue;
                }

                $meta = $ability->get_meta();
                if (!is_array($meta) || empty($meta['show_in_rest'])) {
                    continue;
                }

                if ($ability->check_permissions() === true) {
                    return true;
                }
            }
        } catch (Throwable $e) {
            return false;
        }

        return false;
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
            esc_html__('Amelia:', 'ameliabooking'),
            esc_html__(
                'AI and MCP features require WordPress 6.9 or newer. Update WordPress to enable them. The rest of Amelia continues to work.',
                'ameliabooking'
            )
        );
    }
}
