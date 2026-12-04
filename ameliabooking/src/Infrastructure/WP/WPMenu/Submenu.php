<?php

namespace AmeliaBooking\Infrastructure\WP\WPMenu;

use AmeliaBooking\Domain\Services\Settings\SettingsService;
use AmeliaBooking\Infrastructure\Licence\Licence;
use AmeliaBooking\Infrastructure\WP\Upgrade\UpgradeUrlService;

/**
 * Class Submenu
 *
 * @package AmeliaBooking\Infrastructure\WPMenu
 */
class Submenu
{
    /** @var SubmenuPageHandler $submenuHandler */
    private $submenuHandler;

    /** @var  array $menu */
    private $menu;

    /** @var SettingsService */
    private $settingsService;

    /**
     * Submenu constructor.
     *
     * @param SubmenuPageHandler $submenuHandler
     * @param array              $menu
     * @param SettingsService    $settingsService
     */
    public function __construct($submenuHandler, $menu, SettingsService $settingsService)
    {
        $this->submenuHandler = $submenuHandler;

        $this->menu = $menu;

        $this->settingsService = $settingsService;
    }

    /**
     * Add options in WP menu
     */
    public function addOptionsPages(): void
    {
        $parentSlug = PageSlugService::getParentSlug();

        add_menu_page(
            'Amelia Booking',
            $this->menuTitle(),
            'amelia_read_menu',
            $parentSlug,
            '',
            AMELIA_URL . 'public/img/amelia-logo-admin-icon.svg'
        );

        foreach ($this->menu as $menu) {
            $this->handleMenuItem($menu);
        }

        $welcomeMenu = [
            'parentSlug' => $parentSlug,
            'pageTitle'  => 'Welcome',
            'menuTitle'  => 'Welcome',
            'capability' => 'amelia_read_menu',
            'menuSlug'   => 'wpamelia-welcome',
        ];

        $renderWelcome = function () {
            $this->submenuHandler->render('wpamelia-welcome');
        };

        $this->addSubmenuPage(
            $parentSlug,
            $welcomeMenu['pageTitle'],
            $welcomeMenu['menuTitle'],
            $welcomeMenu['capability'],
            PageSlugService::resolve('wpamelia-welcome'),
            $renderWelcome
        );

        $this->addCanonicalAlias($parentSlug, $welcomeMenu, $renderWelcome);

        remove_submenu_page($parentSlug, $parentSlug);

        self::hideSubmenuPage($parentSlug, PageSlugService::resolve('wpamelia-welcome'));

        $isActive = $this->isPluginActivated();

        if ((!$isActive || !Licence::isPremium()) && current_user_can('manage_options')) {
            $this->addUpgradeMenuItem($isActive);
        }

        add_action('admin_menu', [$this, 'applyWhiteLabelMenuBranding'], 999);
    }

    /**
     * Apply custom plugin name and logo to the top-level Amelia admin menu.
     */
    public function applyWhiteLabelMenuBranding(): void
    {
        $featuresIntegrations = $this->settingsService->getCategorySettings('featuresIntegrations');

        if (!$this->isWhiteLabelFeatureEnabled($featuresIntegrations)) {
            return;
        }

        $whiteLabel = $this->settingsService->getCategorySettings('whiteLabel');

        if (
            empty($whiteLabel['pluginName']) &&
            empty($whiteLabel['hideLogo']) &&
            empty($whiteLabel['pictureFullPath']) &&
            empty($whiteLabel['pictureThumbPath'])
        ) {
            return;
        }

        global $menu;

        $parentSlug = PageSlugService::getParentSlug();

        foreach ($menu as $key => $item) {
            if (!isset($item[2]) || $item[2] !== $parentSlug) {
                continue;
            }

            // White Label is on, so the menu must not keep showing the Amelia name just because no
            // name of its own was configured - the same rule PageSlugService applies to the slug.
            $menuName = !empty($whiteLabel['pluginName'])
                ? $whiteLabel['pluginName']
                : PageSlugService::getDefaultBrandedName();

            // [0] is the menu label, printed as raw markup by menu-header.php.
            $menu[$key][0] = esc_html($menuName);

            // [3] is the page title behind admin.php?page=<parent slug>, which still resolves even
            // though the top level link points at the first submenu. Left unescaped because
            // WordPress escapes it when it renders <title>.
            $menu[$key][3] = $menuName;

            // Hidden logo: drop the icon slot and pull the menu name in to the item's edge.
            // The id lets utilWhiteLabel remove this style when the logo is re-enabled without a reload.
            if (!empty($whiteLabel['hideLogo'])) {
                $menu[$key][6] = 'none';
                add_action('admin_head', static function () use ($parentSlug) {
                    $menuItem = '#toplevel_page_' . $parentSlug;

                    echo '<style id="amelia-white-label-menu-hide-logo">'
                        . '#adminmenu ' . $menuItem . ' .wp-menu-image{display:none!important;}'
                        . '#adminmenu ' . $menuItem . ' .wp-menu-name{padding-left:8px!important;}'
                        . '.rtl #adminmenu ' . $menuItem . ' .wp-menu-name{padding-right:8px!important;}'
                        . '</style>';
                }, 10, 0);

                break;
            }

            $logoUrl = !empty($whiteLabel['pictureThumbPath'])
                ? $whiteLabel['pictureThumbPath']
                : ($whiteLabel['pictureFullPath'] ?? '');

            if (!empty($logoUrl)) {
                // 'none' drops WordPress's own <img>, so the logo below is the only icon left. The
                // selector has to follow the parent slug - menu-header.php derives the <li> id from it.
                $menu[$key][6] = 'none';
                add_action('admin_head', static function () use ($logoUrl, $parentSlug) {
                    echo '<style>#toplevel_page_' . $parentSlug . ' .wp-menu-image{background-image:url('
                        . esc_url($logoUrl)
                        . ')!important;background-size:20px 20px!important;background-position:center!important;'
                        . 'background-repeat:no-repeat!important;}</style>';
                }, 10, 0);
            }

            break;
        }
    }

    private function addUpgradeMenuItem(bool $isActive): void
    {
        $needsActivation = !$isActive && Licence::isPremium();
        $menuTitle = $needsActivation
            ? esc_html__('Activate', 'wpamelia')
            : esc_html__('Upgrade', 'wpamelia');
        $parentSlug = PageSlugService::getParentSlug();

        global $submenu;

        if ($needsActivation) {
            $activationSlug = PageSlugService::relativeUrl('wpamelia-settings', '/activation');

            $this->addSubmenuPage(
                $parentSlug,
                '',
                $menuTitle,
                'amelia_read_menu',
                $activationSlug
            );

            // Style the item by class, as White Label changes both the menu id and the link
            foreach ($submenu[$parentSlug] ?? [] as $key => $item) {
                if ($item[2] === $activationSlug) {
                    $submenu[$parentSlug][$key][4] = 'amelia-activate-link';
                }
            }
        } else {
            $upgradeUrl = UpgradeUrlService::get(UpgradeUrlService::CONTEXT_ADMIN_MENU);

            // Link straight to the pricing page instead of a plugin page that redirects to it, as the redirect breaks
            // where admin requests are proxied (e.g. WordPress Playground). add_submenu_page() normalizes the slug
            // and can't take an external URL, so the item is added to the submenu directly.
            $submenu[$parentSlug][] = [$menuTitle, 'amelia_read_menu', esc_url($upgradeUrl), '', 'amelia-upgrade-link'];

            // Keep old links to the upgrade page working. The page stays registered, hidden from the menu, because
            // WordPress denies access to an unregistered plugin page before admin_init, where the redirect happens.
            $this->addSubmenuPage(
                '',
                '',
                $menuTitle,
                'amelia_read_menu',
                PageSlugService::resolve('wpamelia-upgrade'),
                '__return_null'
            );

            add_action('admin_init', function () use ($upgradeUrl) {
                $page = isset($_GET['page']) ? sanitize_key($_GET['page']) : '';

                if ('wpamelia-upgrade' === PageSlugService::normalize($page)) {
                    wp_redirect($upgradeUrl);
                    exit;
                }
            });
        }

        add_action('admin_enqueue_scripts', function () use ($needsActivation) {
            wp_enqueue_style(
                'amelia-admin-menu',
                AMELIA_URL . 'public/css/backend/admin-menu.css',
                [],
                AMELIA_VERSION
            );

            if ($needsActivation) {
                return;
            }

            wp_enqueue_script(
                'amelia-admin-menu',
                AMELIA_URL . 'public/js/backend/admin-menu.js',
                [],
                AMELIA_VERSION,
                true
            );

            // The activation page is a plugin page, so it should not be opened in a new tab
            wp_localize_script(
                'amelia-admin-menu',
                'wpAmeliaAdminMenu',
                ['openInNewTab' => $needsActivation ? '' : '1']
            );
        });
    }

    /**
     * Get the inline SVG diamond icon for locked features
     *
     * @return string
     */
    private function getDiamondIcon()
    {
        return '<svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" '
            . 'style="width: 17px; height: 16px; margin-left: 8px; vertical-align: middle; display: inline-block;">'
            // phpcs:ignore Generic.Files.LineLength
            . '<path fill="currentColor" d="M17.166 1c.113 0 .308-.006.498.046.149.04.29.107.415.195.16.114.28.27.352.357l4.84 5.869c.077.094.162.197.228.291.054.076.113.17.16.284l.041.122.037.178c.025.18.013.363-.037.54a1.32 1.32 0 0 1-.2.405 5.2 5.2 0 0 1-.23.291L13.265 21.712c-.11.133-.222.27-.327.377a1.316 1.316 0 0 1-.486.33 1.305 1.305 0 0 1-.903 0 1.327 1.327 0 0 1-.487-.33c-.105-.107-.217-.244-.327-.377L.73 9.577c-.078-.094-.163-.196-.23-.29a1.32 1.32 0 0 1-.2-.406 1.32 1.32 0 0 1 0-.717l.042-.122c.046-.114.105-.208.159-.284.066-.094.15-.197.229-.291l4.84-5.87c.072-.087.19-.242.35-.356l.098-.062c.099-.058.206-.103.317-.133.19-.052.386-.046.499-.046h10.332ZM12 19.198l3.416-9.925H8.584L12 19.198Zm-1.725-.402L6.997 9.273H2.422l7.853 9.523Zm3.449 0 7.854-9.523h-4.575l-3.28 9.523ZM17.01 7.773h4.568l-4.305-5.221-.043-.052h-1.959l1.739 5.273Zm-8.44 0h6.86L13.692 2.5H10.31L8.57 7.773ZM6.77 2.5l-.043.052-4.305 5.22H6.99L8.73 2.5H6.77Z"/>'
            . '</svg>';
    }

    public function handleMenuItem(array $menu): void
    {
        if (!isset($menu['menuSlug'])) {
            return;
        }

        $isActive = $this->isPluginActivated();

        // Hide locations if it shouldn't be shown based on license and hideUnavailableFeatures setting
        if ($menu['menuSlug'] === 'wpamelia-locations' && $isActive && !Licence::shouldShowFeature('locations')) {
            return;
        }

        // Hide custom fields if it shouldn't be shown based on license and hideUnavailableFeatures setting
        if ($menu['menuSlug'] === 'wpamelia-customfields' && $isActive && !Licence::shouldShowFeature('customFields')) {
            return;
        }

        if ($menu['menuSlug'] === 'wpamelia-whats-new' && $this->shouldHideExternalLinks()) {
            return;
        }

        // Add diamond icon for locked features or when the purchase code is not entered
        if ($menu['menuSlug'] === 'wpamelia-locations' && (Licence::isFeatureLocked('locations') || !$isActive)) {
            $menu['menuTitle'] = '<span style="display: inline-flex; align-items: center;">'
                . $menu['menuTitle'] . $this->getDiamondIcon() . '</span>';
        }

        if ($menu['menuSlug'] === 'wpamelia-customfields' && (Licence::isFeatureLocked('customFields') || !$isActive)) {
            $menu['menuTitle'] = '<span style="display: inline-flex; align-items: center;">'
                . $menu['menuTitle'] . $this->getDiamondIcon() . '</span>';
        }

        $parentSlug   = PageSlugService::resolve($menu['parentSlug']);
        $canonicalSlug = $menu['menuSlug'];

        $render = function () use ($canonicalSlug) {
            $this->submenuHandler->render($canonicalSlug);
        };

        $this->addSubmenuPage(
            $parentSlug,
            $menu['pageTitle'],
            $menu['menuTitle'],
            $menu['capability'],
            PageSlugService::resolve($canonicalSlug),
            $render
        );

        $this->addCanonicalAlias($parentSlug, $menu, $render);
    }

    /**
     * Keep the slug the plugin shipped with working while White Label renames the visible one.
     *
     * Bookmarks, links inside notification emails and OAuth redirect URIs already registered with
     * Google/Microsoft all point at the canonical slug, so it is registered as a second page and
     * then hidden from the menu - the same trick already used for the Welcome page.
     *
     * @param string   $parentSlug
     * @param array    $menu
     * @param callable $render
     *
     * @return void
     */
    private function addCanonicalAlias($parentSlug, array $menu, $render): void
    {
        if (!PageSlugService::isBranded()) {
            return;
        }

        $canonicalSlug = $menu['menuSlug'];

        $this->addSubmenuPage(
            $parentSlug,
            $menu['pageTitle'],
            $menu['menuTitle'],
            $menu['capability'],
            $canonicalSlug,
            $render
        );

        self::hideSubmenuPage($parentSlug, $canonicalSlug);
    }

    /**
     * Drop a submenu entry from the menu while leaving the page itself reachable.
     *
     * Timing is the whole point of this method. It has to run after admin.php has granted access
     * to the page - removing the entry during admin_menu makes user_can_access_admin_page() deny
     * the page outright - but before wp_enqueue_command_palette_assets(), which serializes
     * $submenu into the command palette on admin_enqueue_scripts at the default priority. A
     * canonical alias left in that payload would put 'wpamelia-*' back into the source of every
     * branded admin page, which is exactly what White Label is meant to keep out of it.
     *
     * The rendered menu is built later still (menu-header.php, after admin_head), so it does not
     * constrain the choice.
     *
     * @param string $parentSlug
     * @param string $slug
     *
     * @return void
     */
    private static function hideSubmenuPage($parentSlug, $slug): void
    {
        add_action('admin_enqueue_scripts', static function () use ($parentSlug, $slug) {
            remove_submenu_page($parentSlug, $slug);
        }, 9);
    }

    /**
     * @noinspection MoreThanThreeArgumentsInspection
     *
     * @param        $parentSlug
     * @param        $pageTitle
     * @param        $menuTitle
     * @param        $capability
     * @param        $menuSlug
     * @param string $function
     */
    private function addSubmenuPage($parentSlug, $pageTitle, $menuTitle, $capability, $menuSlug, $function = '')
    {
        add_submenu_page(
            $parentSlug,
            $pageTitle,
            $menuTitle,
            $capability,
            $menuSlug,
            $function
        );
    }

    /**
     * Menu title passed to add_menu_page().
     *
     * WordPress stores sanitize_title() of this value in $admin_page_hooks at registration,
     * so White Label has to supply the branded name here. Changing the label later does not
     * rewrite that hook identifier. Inactive White Label keeps the shipped title.
     *
     * @return string
     */
    private function menuTitle(): string
    {
        $featuresIntegrations = $this->settingsService->getCategorySettings('featuresIntegrations');

        if (!$this->isWhiteLabelFeatureEnabled($featuresIntegrations)) {
            return 'Amelia';
        }

        $whiteLabel = $this->settingsService->getCategorySettings('whiteLabel');

        return !empty($whiteLabel['pluginName'])
            ? $whiteLabel['pluginName']
            : PageSlugService::getDefaultBrandedName();
    }

    /**
     * Whether the plugin has an entered/validated purchase code.
     */
    private function isPluginActivated(): bool
    {
        return (bool) $this->settingsService->getSetting('activation', 'active');
    }

    /**
     * Check whether white label settings hide external Amelia links.
     *
     * @return bool
     */
    private function shouldHideExternalLinks()
    {
        $featuresIntegrations = $this->settingsService->getCategorySettings('featuresIntegrations');

        if (!$this->isWhiteLabelFeatureEnabled($featuresIntegrations)) {
            return false;
        }

        $whiteLabel = $this->settingsService->getCategorySettings('whiteLabel');

        return !empty($whiteLabel['hideExternalLinks']);
    }

    /**
     * Check whether white label is enabled in settings and available in the current licence.
     *
     * @param array|null $featuresIntegrations
     *
     * @return bool
     */
    private function isWhiteLabelFeatureEnabled($featuresIntegrations)
    {
        $whiteLabelFeature = isset($featuresIntegrations['whiteLabel']) ? $featuresIntegrations['whiteLabel'] : null;

        return $this->isFeatureToggleEnabled($whiteLabelFeature) &&
            Licence::isFeatureEnabledWithLicense('whiteLabel', $whiteLabelFeature);
    }

    /**
     * @param array|null $feature
     */
    private function isFeatureToggleEnabled(?array $feature): bool
    {
        return is_array($feature) &&
            array_key_exists('enabled', $feature) &&
            in_array($feature['enabled'], [true, 1, '1'], true);
    }
}
