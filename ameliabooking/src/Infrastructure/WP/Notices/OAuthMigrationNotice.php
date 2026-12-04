<?php

namespace AmeliaBooking\Infrastructure\WP\Notices;

use AmeliaBooking\Domain\Services\Settings\SettingsService;
use AmeliaBooking\Infrastructure\Licence\Licence;
use AmeliaBooking\Infrastructure\WP\SettingsService\SettingsStorage;
use AmeliaBooking\Infrastructure\WP\Translations\BackendStrings;
use AmeliaBooking\Infrastructure\WP\UserRoles\UserRoles;
use AmeliaBooking\Infrastructure\WP\WPMenu\PageSlugService;

/**
 * WordPress admin banner for shops still using Stripe/Mollie API keys.
 */
class OAuthMigrationNotice
{
    public const USER_META = 'amelia_oauth_migration_notice_dismissed';

    public const AJAX_ACTION = 'amelia_dismiss_oauth_migration_notice';

    /**
     * @var string[]|null
     */
    private static $legacyProviders;

    public static function register(): void
    {
        add_action('admin_notices', [self::class, 'render']);
        add_action('admin_footer', [self::class, 'printNoticeStyles'], 999);
        add_action('wp_ajax_' . self::AJAX_ACTION, [self::class, 'dismiss']);
    }

    public static function printNoticeStyles(): void
    {
        if (!self::shouldDisplay()) {
            return;
        }

        $page = isset($_GET['page']) ? sanitize_text_field(wp_unslash($_GET['page'])) : '';
        $isAmeliaPage = PageSlugService::isPluginPage($page);
        $noticeMargin = $isAmeliaPage ? '5px 15px 2px 35px' : '5px 15px 2px';
        ?>
        <style id="amelia-oauth-migration-notice-styles">
            #wpwrap .notice.amelia-oauth-migration-notice {
                margin: <?php echo esc_html($noticeMargin); ?>;
            }

            #wpwrap .notice.amelia-oauth-migration-notice p {
                margin: 0.5em 0;
                font-size: 13px;
                line-height: 1.54;
            }

            #wpwrap .notice.amelia-oauth-migration-notice p.amelia-oauth-migration-notice__title {
                font-size: 16px;
                line-height: 1.375;
            }
        </style>
        <?php
    }

    public static function render(): void
    {
        if (!self::shouldDisplay()) {
            return;
        }

        $providerLabel = self::getProviderLabel();
        $settingsUrl   = admin_url('admin.php?page=wpamelia-settings#/payment');
        $nonce         = wp_create_nonce(self::AJAX_ACTION);

        $title  = self::getNoticeTitle();
        $copy   = sprintf(BackendStrings::get('oauth_migration_notice_text'), $providerLabel);
        $button = BackendStrings::get('oauth_migration_notice_button');
        ?>
        <div class="notice notice-warning is-dismissible amelia-oauth-migration-notice">
            <p class="amelia-oauth-migration-notice__title"><strong><?php echo esc_html($title); ?></strong></p>
            <p><?php echo esc_html($copy); ?></p>
            <p>
                <a class="button button-primary" href="<?php echo esc_url($settingsUrl); ?>"><?php echo esc_html($button); ?></a>
            </p>
        </div>
        <script>
            (function ($) {
                $(function () {
                    $('.amelia-oauth-migration-notice').on('click', '.notice-dismiss', function () {
                        $.post(ajaxurl, {
                            action: '<?php echo esc_js(self::AJAX_ACTION); ?>',
                            nonce: '<?php echo esc_js($nonce); ?>'
                        });
                    });
                });
            })(jQuery);
        </script>
        <?php
    }

    public static function dismiss(): void
    {
        if (!self::currentUserCanSeeNotice()) {
            wp_send_json_error(null, 403);
        }

        check_ajax_referer(self::AJAX_ACTION, 'nonce');

        $userId = get_current_user_id();

        if ($userId) {
            update_user_meta($userId, self::USER_META, 1);
        }

        wp_send_json_success();
    }

    public static function shouldDisplay(): bool
    {
        if (!is_admin() || !self::currentUserCanSeeNotice()) {
            return false;
        }

        if ((int) get_user_meta(get_current_user_id(), self::USER_META, true) === 1) {
            return false;
        }

        return self::getLegacyProviders() !== [];
    }

    /**
     * @return string[]
     */
    public static function getLegacyProviders(): array
    {
        if (self::$legacyProviders !== null) {
            return self::$legacyProviders;
        }

        $settingsService = new SettingsService(new SettingsStorage());

        self::$legacyProviders = self::resolveLegacyProvidersFromSettings(
            $settingsService->getSetting('payments', 'stripe', []),
            $settingsService->getSetting('payments', 'mollie', []),
            $settingsService->getSetting('featuresIntegrations', 'stripe', []),
            $settingsService->getSetting('featuresIntegrations', 'mollie', [])
        );

        return self::$legacyProviders;
    }

    /**
     * @param mixed $stripeSettings
     * @param mixed $mollieSettings
     * @param mixed $stripeFeatureIntegration
     * @param mixed $mollieFeatureIntegration
     *
     * @return string[]
     */
    public static function resolveLegacyProvidersFromSettings(
        $stripeSettings,
        $mollieSettings,
        $stripeFeatureIntegration = null,
        $mollieFeatureIntegration = null
    ): array {
        $providers = [];

        if (
            self::isGatewayEligibleForNotice('stripe', $stripeSettings, $stripeFeatureIntegration)
            && self::isLegacyKeyConnection($stripeSettings, ['livePublishableKey', 'liveSecretKey', 'testPublishableKey', 'testSecretKey'])
        ) {
            $providers[] = 'stripe';
        }

        if (
            self::isGatewayEligibleForNotice('mollie', $mollieSettings, $mollieFeatureIntegration)
            && self::isLegacyKeyConnection($mollieSettings, ['liveApiKey', 'testApiKey'])
        ) {
            $providers[] = 'mollie';
        }

        return $providers;
    }

    /**
     * @param mixed $paymentSettings
     * @param mixed $featureIntegrationSettings
     */
    public static function isGatewayEligibleForNotice(string $gateway, $paymentSettings, $featureIntegrationSettings): bool
    {
        if (!is_array($paymentSettings) || empty($paymentSettings['enabled'])) {
            return false;
        }

        if (!is_array($featureIntegrationSettings)) {
            return false;
        }

        return Licence::isFeatureEnabledWithLicense($gateway, $featureIntegrationSettings);
    }

    private static function currentUserCanSeeNotice(): bool
    {
        return UserRoles::getUserAmeliaRole(wp_get_current_user()) === 'admin';
    }

    /**
     * @param mixed    $settings
     * @param string[] $keyFields
     */
    private static function isLegacyKeyConnection($settings, array $keyFields): bool
    {
        if (!is_array($settings) || self::hasOAuthToken($settings)) {
            return false;
        }

        foreach ($keyFields as $key) {
            if (!isset($settings[$key]) || !is_string($settings[$key])) {
                continue;
            }

            if (trim($settings[$key]) !== '') {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, mixed> $settings
     */
    private static function hasOAuthToken(array $settings): bool
    {
        $accessToken = $settings['accessToken'] ?? null;

        if (!is_array($accessToken)) {
            return false;
        }

        if (!empty($accessToken['access_token'])) {
            return true;
        }

        if (!empty($accessToken['stripe_publishable_key'])) {
            return true;
        }

        return false;
    }

    private static function getNoticeTitle(): string
    {
        return sprintf(
            BackendStrings::get('oauth_migration_notice_title'),
            self::getProviderLabel()
        );
    }

    private static function getProviderLabel(): string
    {
        $providers = self::getLegacyProviders();

        if ($providers === ['stripe', 'mollie']) {
            return BackendStrings::get('oauth_migration_notice_providers_both');
        }

        if ($providers === ['mollie']) {
            return BackendStrings::get('mollie');
        }

        return BackendStrings::get('stripe');
    }
}
