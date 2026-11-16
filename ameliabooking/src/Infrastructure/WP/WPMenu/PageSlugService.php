<?php

namespace AmeliaBooking\Infrastructure\WP\WPMenu;

use AmeliaBooking\Domain\Services\Settings\SettingsService;

/**
 * Resolves the admin page slugs used in wp-admin/admin.php?page=...
 *
 * The plugin ships with the canonical "amelia" parent slug and "wpamelia-*" submenu slugs. When
 * White Label is active the visible menu is registered under the generic DEFAULT_BRANDED_PREFIX
 * instead, so neither the address bar nor the browser status-bar link preview exposes the Amelia
 * name. The prefix is fixed - there is nothing for an admin to configure.
 *
 * The canonical slugs stay registered as hidden aliases (see Submenu::addOptionsPages), which is
 * why every consumer must normalize an incoming page parameter before comparing it to a literal.
 *
 * @package AmeliaBooking\Infrastructure\WP\WPMenu
 */
class PageSlugService
{
    /** @var string Prefix of every submenu slug shipped with the plugin */
    public const CANONICAL_PREFIX = 'wpamelia';

    /** @var string Slug of the top level menu shipped with the plugin */
    public const CANONICAL_PARENT_SLUG = 'amelia';

    /**
     * Prefix the visible slugs use while White Label is on.
     *
     * Deliberately generic and two-part: 'booking' or 'appointments' alone would be the first
     * choice of every booking plugin, and admin.php?page= is a site wide namespace, so a collision
     * there makes add_menu_page() silently overwrite one of the two menus.
     *
     * @var string
     */
    public const DEFAULT_BRANDED_PREFIX = 'wpbooking';

    /**
     * Menu label shown while White Label is on and no name of its own is configured.
     *
     * Kept next to the slug default because the two answer the same question: White Label is on,
     * so neither the URL nor the label may keep showing the Amelia name just because the admin
     * left the plugin name empty.
     *
     * @var string
     */
    public const DEFAULT_BRANDED_NAME = 'Booking';

    /** @var string|null Resolved once per request; reset through resetCache() */
    private static $prefix = null;

    /** @var SettingsService */
    private $settingsService;

    /**
     * @param SettingsService $settingsService
     */
    public function __construct(SettingsService $settingsService)
    {
        $this->settingsService = $settingsService;
    }

    /**
     * Prefix that the visible submenu slugs are registered under.
     *
     * @return string
     */
    public static function getPrefix(): string
    {
        if (self::$prefix === null) {
            self::$prefix = self::resolvePrefix();
        }

        return self::$prefix;
    }

    /**
     * Slug of the visible top level menu.
     *
     * @return string
     */
    public static function getParentSlug(): string
    {
        return self::isBranded() ? self::getPrefix() : self::CANONICAL_PARENT_SLUG;
    }

    /**
     * Whether the visible slugs differ from the ones shipped with the plugin.
     *
     * @return bool
     */
    public static function isBranded(): bool
    {
        return self::getPrefix() !== self::CANONICAL_PREFIX;
    }

    /**
     * Translate a canonical slug into the one the menu is actually registered under.
     *
     * Call sites keep spelling the canonical slug, e.g. resolve('wpamelia-dashboard').
     *
     * @param string $canonicalSlug
     *
     * @return string
     */
    public static function resolve(string $canonicalSlug): string
    {
        if (!self::isBranded()) {
            return $canonicalSlug;
        }

        if ($canonicalSlug === self::CANONICAL_PARENT_SLUG) {
            return self::getParentSlug();
        }

        if (strpos($canonicalSlug, self::CANONICAL_PREFIX . '-') === 0) {
            return self::getPrefix() . substr($canonicalSlug, strlen(self::CANONICAL_PREFIX));
        }

        return $canonicalSlug;
    }

    /**
     * Translate any incoming page parameter back to its canonical slug.
     *
     * Handles both the branded slug and the canonical alias, so comparisons against literals
     * such as 'wpamelia-customize' keep working whichever URL the request came in on.
     *
     * @param string|null $page
     *
     * @return string
     */
    public static function normalize(?string $page): string
    {
        $page = (string)$page;

        if ($page === '') {
            return '';
        }

        if (strpos($page, self::CANONICAL_PREFIX . '-') === 0) {
            return $page;
        }

        $prefix = self::getPrefix();

        if (self::isBranded()) {
            if ($page === self::getParentSlug()) {
                return self::CANONICAL_PARENT_SLUG;
            }

            if (strpos($page, $prefix . '-') === 0) {
                return self::CANONICAL_PREFIX . substr($page, strlen($prefix));
            }
        }

        return $page;
    }

    /**
     * Whether the given page parameter belongs to one of the plugin's admin pages.
     *
     * @param string|null $page
     *
     * @return bool
     */
    public static function isPluginPage(?string $page): bool
    {
        $normalized = self::normalize($page);

        return $normalized === self::CANONICAL_PARENT_SLUG ||
            strpos($normalized, self::CANONICAL_PREFIX . '-') === 0;
    }

    /**
     * Admin URL for a page, built from its canonical slug.
     *
     * @param string $canonicalSlug
     * @param string $hash          Fragment without the leading '#', e.g. '/manage/1'
     * @param array  $params        Extra query arguments
     *
     * @return string
     */
    public static function url(string $canonicalSlug, string $hash = '', array $params = []): string
    {
        return admin_url(self::relativeUrl($canonicalSlug, $hash, $params));
    }

    /**
     * Admin URL that always uses the canonical slug.
     *
     * Reserved for values that are registered with third parties and therefore must not move,
     * most importantly OAuth redirect URIs. The canonical alias resolves to the same page.
     *
     * @param string $canonicalSlug
     * @param string $hash
     * @param array  $params
     *
     * @return string
     */
    public static function canonicalUrl(string $canonicalSlug, string $hash = '', array $params = []): string
    {
        $query = $params ? '&' . http_build_query($params) : '';
        $fragment = $hash !== '' ? '#' . ltrim($hash, '#') : '';

        return admin_url('admin.php?page=' . $canonicalSlug . $query . $fragment);
    }

    /**
     * Admin URL relative to wp-admin/, e.g. 'admin.php?page=wpamelia-dashboard'.
     *
     * @param string $canonicalSlug
     * @param string $hash
     * @param array  $params
     *
     * @return string
     */
    public static function relativeUrl(string $canonicalSlug, string $hash = '', array $params = []): string
    {
        $query = $params ? '&' . http_build_query($params) : '';
        $fragment = $hash !== '' ? '#' . ltrim($hash, '#') : '';

        return 'admin.php?page=' . self::resolve($canonicalSlug) . $query . $fragment;
    }

    /**
     * Translated menu label used while White Label is on and no name of its own is configured.
     *
     * Returned unescaped; escape it at the render site.
     *
     * @return string
     */
    public static function getDefaultBrandedName(): string
    {
        if (!function_exists('__')) {
            return self::DEFAULT_BRANDED_NAME;
        }

        // Spelled out so the string extractor picks it up; it must stay in sync with the constant.
        return __('Booking', 'wpamelia');
    }

    /**
     * Forget the resolved prefix, so a settings update takes effect within the same request.
     *
     * @return void
     */
    public static function resetCache(): void
    {
        self::$prefix = null;
    }

    /**
     * @return string
     */
    private static function resolvePrefix(): string
    {
        if (!function_exists('get_option')) {
            return self::CANONICAL_PREFIX;
        }

        try {
            $container = require AMELIA_PATH . '/src/Infrastructure/ContainerConfig/container.php';

            /** @var self $service */
            $service = $container->get('infrastructure.wp.pageSlug.service');

            return $service->settingsService->isFeatureEnabled('whiteLabel')
                ? self::DEFAULT_BRANDED_PREFIX
                : self::CANONICAL_PREFIX;
        } catch (\Exception $e) {
            return self::CANONICAL_PREFIX;
        }
    }
}
