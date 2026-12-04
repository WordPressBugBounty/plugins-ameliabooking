<?php

/**
 * @copyright © Melograno Ventures. All rights reserved.
 * @licence   See LICENCE.md for license details.
 */

namespace AmeliaBooking\Infrastructure\WP\GutenbergBlock;

use AmeliaBooking\Plugin;

/**
 * Editor-only live preview of Amelia blocks.
 *
 * The block editor shows the real frontend form in an iframe served by admin-ajax. The form itself is not changed,
 * the preview only wraps the regular shortcode output in a minimal document.
 *
 * @package AmeliaBooking\Infrastructure\WP\GutenbergBlock
 */
class LivePreview
{
    public const AJAX_ACTION = 'amelia_gutenberg_live_preview';

    public const NONCE_ACTION = 'amelia_gutenberg_live_preview';

    public const NONCE_REFRESH_ACTION = 'amelia_gutenberg_live_preview_nonce';

    /**
     * Shortcode attributes that only control how the form is opened on the page (button, popup, after an IvyForms
     * form is submitted). The preview always shows the form itself.
     */
    private const TRIGGER_ATTRIBUTES = ['trigger', 'trigger_type', 'in_dialog', 'ivy'];

    public static function init(): void
    {
        add_action('wp_ajax_' . self::AJAX_ACTION, [__CLASS__, 'handlePreviewRequest']);
        add_action('wp_ajax_' . self::NONCE_REFRESH_ACTION, [__CLASS__, 'handleNonceRequest']);

        // The iframed editor canvas only receives styles enqueued on enqueue_block_assets (the legacy and panel blocks'
        // placeholder too: enqueued on enqueue_block_editor_assets it only reaches the editor page around the canvas).
        add_action('enqueue_block_assets', [__CLASS__, 'enqueueCanvasStyles']);
    }

    public static function enqueueCanvasStyles(): void
    {
        if (!is_admin() || !function_exists('get_current_screen')) {
            return;
        }

        $screen = get_current_screen();

        if (!$screen || !method_exists($screen, 'is_block_editor') || !$screen->is_block_editor()) {
            return;
        }

        wp_enqueue_style(
            'amelia_gutenberg_placeholder_styles',
            AMELIA_URL . 'public/js/gutenberg/amelia-gutenberg-placeholder.css',
            [],
            AMELIA_VERSION
        );

        wp_enqueue_style(
            'amelia_gutenberg_live_preview_styles',
            AMELIA_URL . 'public/js/gutenberg/amelia-live-preview.css',
            [],
            AMELIA_VERSION
        );
    }

    /**
     * Enqueue the shared editor component (once, with the shared block icon). Blocks use it at render time.
     */
    public static function enqueueEditorAssets(): void
    {
        wp_enqueue_script(
            'amelia_gutenberg_live_preview',
            AMELIA_URL . 'public/js/gutenberg/amelia-live-preview.js',
            ['wp-element'],
            AMELIA_VERSION
        );

        wp_localize_script(
            'amelia_gutenberg_live_preview',
            'wpAmeliaGutenbergLivePreview',
            [
                'ajaxUrl'            => admin_url('admin-ajax.php'),
                'action'             => self::AJAX_ACTION,
                'nonceRefreshAction' => self::NONCE_REFRESH_ACTION,
                'nonce'              => wp_create_nonce(self::NONCE_ACTION),
                'eventsUrl'          => current_user_can('amelia_read_events')
                    ? admin_url('admin.php?page=wpamelia-events')
                    : '',
                'strings'            => [
                    'loading'          => __('Loading form preview…', 'wpamelia'),
                    'updating'         => __('Updating preview…', 'wpamelia'),
                    'error'            => __('Preview failed to load.', 'wpamelia'),
                    'retry'            => __('Retry', 'wpamelia'),
                    'iframeTitle'      => __('Form preview', 'wpamelia'),
                    'noUpcomingEvents' => __('There are no upcoming events to show.', 'wpamelia'),
                    'createEvent'      => __('Create an event', 'wpamelia'),
                ],
            ]
        );
    }

    /**
     * Returns a fresh preview nonce when the one printed on page load has expired (long editor sessions).
     */
    public static function handleNonceRequest(): void
    {
        if (!current_user_can('edit_posts')) {
            wp_send_json_error(null, 403);
        }

        wp_send_json_success(['nonce' => wp_create_nonce(self::NONCE_ACTION)]);
    }

    public static function handlePreviewRequest(): void
    {
        // The editor POSTs the request into the iframe; there is no GET path. Checked first, so any logged-in
        // user gets 405 for another method (logged-out requests never get here: admin-ajax answers 400).
        if (!isset($_SERVER['REQUEST_METHOD']) || strtoupper($_SERVER['REQUEST_METHOD']) !== 'POST') {
            self::outputDocument(self::getErrorHtml(), 'invalid', 405);
        }

        if (!current_user_can('edit_posts')) {
            self::outputDocument(self::getErrorHtml(), 'forbidden', 403);
        }

        if (!check_ajax_referer(self::NONCE_ACTION, 'nonce', false)) {
            self::outputDocument(self::getErrorHtml(), 'nonce', 403);
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified above
        $shortCode = isset($_POST['short_code']) ? trim(wp_unslash((string)$_POST['short_code'])) : '';

        $parsed  = self::parseShortCode($shortCode);
        $handler = $parsed ? Plugin::getShortcodeHandler($parsed['tag']) : null;

        if ($handler === null) {
            self::outputDocument(self::getErrorHtml(), 'invalid', 400);
        }

        $attributes = array_diff_key($parsed['attributes'], array_flip(self::TRIGGER_ATTRIBUTES));

        // Same handler Amelia binds to the tag on the frontend. Frontend shortcodes are not registered in
        // admin requests, and calling the handler directly also means nothing else in the string can run.
        $content = call_user_func([$handler, 'shortcodeHandler'], $attributes, '', $parsed['tag']);

        self::outputDocument((string)$content, '', 200);
    }

    /**
     * The preview runs the frontend wp_head() inside an admin (admin-ajax) request. There wp_enqueue_emoji_styles()
     * only unhooks the admin_print_styles copy of the deprecated print_emoji_styles(), so the wp_print_styles one
     * would still run from wp_head(): a deprecation notice and the emoji styles printed a second time. The
     * enqueued emoji styles are kept.
     */
    private static function prepareHead(): void
    {
        if (function_exists('wp_enqueue_emoji_styles')) {
            remove_action('wp_print_styles', 'print_emoji_styles');
        }
    }

    /**
     * Accepts exactly one self-contained shortcode, e.g. [ameliastepbooking layout="1"].
     *
     * @param string $shortCode
     *
     * @return array|null ['tag' => string, 'attributes' => array]
     */
    public static function parseShortCode(string $shortCode): ?array
    {
        // No nested brackets, so the string cannot contain a second shortcode or enclosed content.
        if (!preg_match('/^\[([A-Za-z0-9_-]+)((?:\s[^\[\]]*)?)\]$/', $shortCode, $matches)) {
            return null;
        }

        $attributes = shortcode_parse_atts(rtrim(trim($matches[2]), '/'));

        return [
            'tag'        => $matches[1],
            'attributes' => is_array($attributes) ? $attributes : [],
        ];
    }

    private static function getErrorHtml(): string
    {
        return '<p class="amelia-gutenberg-live-preview-error">' .
            esc_html__('Preview failed to load.', 'wpamelia') .
            '</p>';
    }

    /**
     * @param string $content Shortcode HTML.
     * @param string $error   Error reason reported to the editor, empty on success.
     * @param int    $status  HTTP status.
     */
    private static function outputDocument(string $content, string $error, int $status): void
    {
        status_header($status);
        nocache_headers();
        header('Content-Type: text/html; charset=' . get_bloginfo('charset'));

        ?>
        <!DOCTYPE html>
        <html <?php language_attributes(); ?>>
        <head>
            <meta charset="<?php bloginfo('charset'); ?>">
            <meta name="viewport" content="width=device-width, initial-scale=1">
            <script>
                // Read by the frontend forms: the customer and employee panels start signed out and show their
                // login form, never the editor's own account.
                window.ameliaEditorPreview = true;
            </script>
            <?php if ($error === '') {
                self::prepareHead();
                wp_head();
            } ?>
            <style>
                html, body {
                    margin: 0;
                    padding: 0;
                }

                /* Outer vertical margin of the form wrappers is page spacing; the editor block has its own. */
                .amelia-gutenberg-live-preview-body .am-fs__wrapper,
                .amelia-gutenberg-live-preview-body .am-fc__wrapper,
                .amelia-gutenberg-live-preview-body .am-elf,
                .amelia-gutenberg-live-preview-body .am-ecf {
                    margin-top: 0 !important;
                    margin-bottom: 0 !important;
                }

                .amelia-gutenberg-live-preview-error {
                    margin: 0;
                    padding: 16px;
                    color: #b32d2e;
                    font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Oxygen-Sans, Ubuntu,
                        Cantarell, "Helvetica Neue", sans-serif;
                }
            </style>
        </head>
        <body class="amelia-gutenberg-live-preview-body">
        <?php echo $content; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- shortcode HTML ?>
        <script>
            (function () {
                var error = <?php echo wp_json_encode($error); ?>;

                // The editor listens in the top window (the block editor canvas is itself an iframe).
                function post(message) {
                    window.top.postMessage(message, window.location.origin);
                }

                if (error) {
                    post({type: 'ameliaGutenbergLivePreviewError', reason: error});

                    return;
                }

                /*
                 * The editor shows the preview only once the Amelia form has mounted, not as soon as the page has some
                 * height (a PHP notice, cookie banner or theme header must not count). Before mounting, the shortcode
                 * root only holds the form's custom element placeholder (e.g. <step-form-wrapper>); Vue replaces it
                 * with the rendered form, which also holds Amelia's own "Oops…" card. While the form loads its data
                 * it shows Element Plus loading skeletons (.el-skeleton, removed once loaded), so the form counts as
                 * mounted only when none of them is visible, otherwise the block would jump from the skeleton height
                 * to the real one.
                 */
                function isVisible(node) {
                    var rect = node.getBoundingClientRect();

                    return rect.width > 0 && rect.height > 0;
                }

                function isFormMounted() {
                    var children = document.querySelectorAll('div[id^="amelia-v2-booking-"] > *');
                    var skeletons = document.querySelectorAll('div[id^="amelia-v2-booking-"] .el-skeleton');
                    var mounted = false;
                    var i;

                    for (i = 0; i < children.length; i++) {
                        if (children[i].tagName.indexOf('-') === -1 && isVisible(children[i])) {
                            mounted = true;
                        }
                    }

                    for (i = 0; mounted && i < skeletons.length; i++) {
                        if (isVisible(skeletons[i])) {
                            mounted = false;
                        }
                    }

                    return mounted;
                }

                var scheduled = false;

                function reportHeight() {
                    scheduled = false;

                    var doc = document.documentElement;
                    var body = document.body;

                    post({
                        type: 'ameliaGutenbergLivePreviewHeight',
                        // Content height only: documentElement.scrollHeight never drops below the iframe
                        // height, so a shorter form would keep the previous, taller frame size.
                        height: Math.max(
                            doc ? doc.offsetHeight : 0,
                            body ? body.scrollHeight : 0,
                            body ? body.offsetHeight : 0
                        ),
                        ready: isFormMounted()
                    });
                }

                function scheduleReport() {
                    if (!scheduled) {
                        scheduled = true;
                        // A timer, not requestAnimationFrame: the loading frame is hidden behind the current one.
                        window.setTimeout(reportHeight, 0);
                    }
                }

                window.addEventListener('load', reportHeight);

                if (window.ResizeObserver && document.body) {
                    new ResizeObserver(scheduleReport).observe(document.body);
                }

                // The form can mount without changing the body size (it replaces a placeholder of the same height).
                if (window.MutationObserver && document.body) {
                    new MutationObserver(scheduleReport).observe(document.body, {childList: true, subtree: true});
                }
            })();
        </script>
        <?php if ($error === '') {
            wp_footer();
        } ?>
        </body>
        </html>
        <?php

        exit;
    }
}
