<?php

/**
 * @copyright © Melograno Ventures. All rights reserved.
 * @licence   See LICENCE.md for license details.
 */

namespace AmeliaBooking\Infrastructure\WP\ShortcodeService;

/**
 * Class ReviewFormShortcodeService
 *
 * @package AmeliaBooking\Infrastructure\WP\ShortcodeService
 */
class ReviewFormShortcodeService
{
    /**
     * A valid rating link always opens the review page, including while Ratings & Reviews
     * is switched off. The form itself explains that ratings are unavailable. The token is
     * not invalidated, so the same link works again after the feature is turned back on.
     */
    public static function maybeEnqueueReviewForm(): void
    {
        if (is_admin() || !self::isReviewToken() || !self::isSiteHomeRequest()) {
            return;
        }

        add_action('template_redirect', [self::class, 'renderStandaloneReviewPage'], 0);
    }

    private static function isReviewToken(): bool
    {
        if (empty($_GET['review']) || !is_string($_GET['review'])) {
            return false;
        }

        $review = wp_unslash($_GET['review']);

        return is_string($review) && preg_match('/\A[A-Za-z0-9]{32}\z/', $review) === 1;
    }

    private static function isSiteHomeRequest(): bool
    {
        $requestUri = isset($_SERVER['REQUEST_URI']) ? wp_unslash($_SERVER['REQUEST_URI']) : '';
        $requestPath = wp_parse_url(is_string($requestUri) ? $requestUri : '', PHP_URL_PATH);
        $requestPath = is_string($requestPath) ? untrailingslashit($requestPath) : '';

        $homePath = wp_parse_url(home_url('/'), PHP_URL_PATH);
        $homePath = is_string($homePath) ? untrailingslashit($homePath) : '';

        return $requestPath === $homePath;
    }

    /**
     * @param array $atts
     *
     * @return string
     */
    public static function shortcodeHandler($atts): string
    {
        $atts = shortcode_atts(
            [
                'token'   => !empty($_GET['review']) ? sanitize_text_field(wp_unslash($_GET['review'])) : '',
                'counter' => AmeliaBookingShortcodeService::$counter,
            ],
            $atts
        );

        AmeliaBookingShortcodeService::prepareScriptsAndStyles();

        ob_start();
        include AMELIA_PATH . '/view/frontend/review-form.inc.php';
        $html = (string)ob_get_contents();
        ob_end_clean();

        return $html;
    }

    public static function renderStandaloneReviewPage(): void
    {
        if (empty($_GET['review'])) {
            return;
        }

        AmeliaBookingShortcodeService::prepareScriptsAndStyles();

        $atts = [
            'token'   => sanitize_text_field(wp_unslash($_GET['review'])),
            'counter' => AmeliaBookingShortcodeService::$counter,
        ];

        status_header(200);
        nocache_headers();

        add_filter(
            'pre_get_document_title',
            static function () {
                return __('Leave a review', 'wpamelia');
            },
            99
        );

        include AMELIA_PATH . '/view/frontend/review-form-page.inc.php';
        exit;
    }
}
