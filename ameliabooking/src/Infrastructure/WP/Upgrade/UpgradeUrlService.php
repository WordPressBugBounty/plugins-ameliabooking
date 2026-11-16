<?php

/**
 * @copyright © Melograno Ventures. All rights reserved.
 * @licence   See LICENCE.md for license details.
 */

namespace AmeliaBooking\Infrastructure\WP\Upgrade;

class UpgradeUrlService
{
    public const CONTEXT_PLUGINS_PAGE = 'plugins_page';
    public const CONTEXT_ADMIN_MENU = 'admin_menu';
    public const CONTEXT_DASHBOARD = 'dashboard';

    private const URLS = [
        self::CONTEXT_PLUGINS_PAGE => 'https://wpamelia.com/pricing/?utm_source=wp_org&utm_medium=wp_org&utm_content=plugin_row&utm_campaign=wp_org',
        self::CONTEXT_ADMIN_MENU   => 'https://wpamelia.com/pricing/?utm_source=lite&utm_medium=dashboard&utm_content=amelia&utm_campaign=amelia-utm',
        self::CONTEXT_DASHBOARD    => 'https://wpamelia.com/pricing/?utm_source=lite&utm_medium=upgrade-top&utm_content=amelia&utm_campaign=amelia-utm',
    ];

    public static function get(string $context): string
    {
        $url = self::URLS[$context];

        $args = apply_filters('amelia_upgrade_url_args', [], $context);

        if (!is_array($args)) {
            return $url;
        }

        wp_parse_str((string)wp_parse_url($url, PHP_URL_QUERY), $defaultArgs);

        $extraArgs = [];

        foreach ($args as $key => $value) {
            if (is_string($key) && $key !== '' && is_scalar($value) && !array_key_exists($key, $defaultArgs)) {
                $extraArgs[rawurlencode($key)] = rawurlencode((string)$value);
            }
        }

        return $extraArgs ? add_query_arg($extraArgs, $url) : $url;
    }
}
