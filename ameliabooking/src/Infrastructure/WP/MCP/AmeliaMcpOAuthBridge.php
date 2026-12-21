<?php

/**
 * @copyright © Melograno Ventures. All rights reserved.
 * @licence   See LICENCE.md for license details.
 */

declare(strict_types=1);

namespace AmeliaBooking\Infrastructure\WP\MCP;

use Throwable;
use WP_Application_Passwords;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Lets OAuth MCP clients (Claude.ai, ChatGPT, Cursor, Grok) connect to the Amelia MCP server URL
 * through the OAuth server of an installed provider plugin. Amelia issues no tokens of its own:
 *
 *  1. an unauthenticated request to the Amelia route gets `WWW-Authenticate: Bearer resource_metadata=…`;
 *  2. the RFC 9728 protected-resource document for the Amelia route names the Amelia URL as the resource
 *     and the provider as the authorization server (the provider would otherwise answer with its own route);
 *  3. a provider-issued access token is accepted on the Amelia route only, with the provider's own checks.
 *
 * Supported provider: Enable Abilities for MCP (bundles wp-media/mcp-oauth). Without it nothing here runs
 * and the Amelia route keeps WordPress sessions and Application Passwords.
 */
class AmeliaMcpOAuthBridge
{
    public const ROUTE = '/mcp/amelia-mcp-server';

    private const PROVIDER_AUDIENCE_ROUTE = 'mcp/mcp-oauth-server';

    private const WELL_KNOWN_PREFIX = '/.well-known/oauth-protected-resource';

    // The provider's classes, called by name: they belong to another plugin.
    private const PROVIDER_JWT = '\\WPMedia\\MCP\\OAuth\\Auth\\JWT';

    private const PROVIDER_SECRET = '\\WPMedia\\MCP\\OAuth\\Auth\\SecretManager';

    private const PROVIDER_CONTEXT = '\\WPMedia\\MCP\\OAuth\\Context';

    public const SETUP_MISSING = 'missing';

    public const SETUP_INACTIVE = 'inactive';

    public const SETUP_DISABLED = 'disabled';

    public const SETUP_READY = 'ready';

    private const PROVIDER_NAME = 'Enable Abilities for MCP';

    private const PROVIDER_PLUGIN_BASENAME = 'enable-abilities-for-mcp.php';

    private const PROVIDER_SETTINGS_PAGE = 'ewpa-settings';

    private const PROVIDER_CONNECTORS_OPTION = 'ewpa_oauth_connectors_enabled';

    // The provider's token endpoint keeps one of these per OAuth session, keyed by its Application Password.
    private const PROVIDER_SESSION_META_PREFIX = 'mcp_refresh_jti_';

    // The provider records here which site (blog ID) created each OAuth session.
    private const PROVIDER_SESSION_SITE_META_PREFIX = 'ewpa_oauth_session_site_';

    /** @var string REQUEST_URI as received; the provider rewrites it on init. */
    private static $originalUri = '';

    public static function init(): void
    {
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- only parsed for its path and compared.
        self::$originalUri = isset($_SERVER['REQUEST_URI']) ? (string) wp_unslash($_SERVER['REQUEST_URI']) : '';

        // Before the provider strips the path suffix of .well-known URLs (init, priority 0).
        add_action('init', array(self::class, 'serveProtectedResource'), -10);
        // REST and rewrite are initialised here, and it runs before the route's permission callback.
        add_filter('rest_pre_dispatch', array(self::class, 'authenticateBearer'), 5, 3);
        add_filter('rest_post_dispatch', array(self::class, 'addWwwAuthenticate'), 10, 3);
        add_filter('wpmedia_mcp_oauth_trusted_publishers', array(self::class, 'addTrustedPublishers'));
    }

    /**
     * The provider's JWT classes are loaded and its OAuth server is switched on.
     */
    public static function isProviderReady(): bool
    {
        return class_exists(self::PROVIDER_JWT)
            && class_exists(self::PROVIDER_SECRET)
            && (bool) get_option('ewpa_oauth_enabled')
            && self::isProviderServerEnabled();
    }

    /**
     * The provider's library can also switch its OAuth server off with the
     * wpmedia_mcp_oauth_server_enabled filter while the provider's option stays on.
     */
    private static function isProviderServerEnabled(): bool
    {
        if (!class_exists(self::PROVIDER_CONTEXT)) {
            return true;
        }

        $context = self::PROVIDER_CONTEXT;

        return (bool) call_user_func(array(new $context(), 'is_enabled'));
    }

    /**
     * Where the provider plugin stands, for the MCP settings screen, with a link to the WordPress screen
     * for the admin's next step: the plugin search, the plugin list or the plugin's settings. Amelia never
     * installs or activates the plugin itself. The link is empty when the admin may not take that step.
     *
     * @return array{status: string, chatgptEnabled: bool, actionUrl: string}
     */
    public static function providerSetup(): array
    {
        if (!function_exists('get_plugins')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }

        $pluginFile = self::findProviderPluginFile(array_keys(get_plugins()));
        $active     = $pluginFile !== null && is_plugin_active($pluginFile);
        $actionUrl  = '';

        if ($active) {
            $actionUrl = current_user_can('manage_options')
                ? admin_url('options-general.php?page=' . self::PROVIDER_SETTINGS_PAGE)
                : '';
        } elseif ($pluginFile !== null) {
            $actionUrl = current_user_can('activate_plugins')
                ? add_query_arg('s', rawurlencode(self::PROVIDER_NAME), admin_url('plugins.php'))
                : '';
        } elseif (current_user_can('install_plugins')) {
            $actionUrl = add_query_arg(
                array('s' => rawurlencode(self::PROVIDER_NAME), 'tab' => 'search', 'type' => 'term'),
                admin_url('plugin-install.php')
            );
        }

        return array(
            'status'         => self::providerSetupStatus($pluginFile !== null, $active, self::isProviderReady()),
            'chatgptEnabled' => (bool) get_option(self::PROVIDER_CONNECTORS_OPTION),
            'actionUrl'      => $actionUrl,
        );
    }

    /**
     * Whether an Application Password belongs to an OAuth session of the provider (an AI assistant that
     * signed in with one click), so the MCP screen can list it next to Amelia's own and revoke it.
     */
    public static function isOAuthSession(int $userId, string $uuid): bool
    {
        return $uuid !== '' && get_user_meta($userId, self::PROVIDER_SESSION_META_PREFIX . $uuid, true) !== '';
    }

    /**
     * Drops the provider's records of a revoked OAuth session, as the provider does when it revokes one.
     */
    public static function forgetOAuthSession(int $userId, string $uuid): void
    {
        delete_user_meta($userId, self::PROVIDER_SESSION_META_PREFIX . $uuid);
        delete_user_meta($userId, self::PROVIDER_SESSION_SITE_META_PREFIX . $uuid);
    }

    public static function providerSetupStatus(bool $installed, bool $active, bool $ready): string
    {
        if ($ready) {
            return self::SETUP_READY;
        }

        if (!$installed) {
            return self::SETUP_MISSING;
        }

        return $active ? self::SETUP_DISABLED : self::SETUP_INACTIVE;
    }

    /**
     * @param array<int|string, mixed> $pluginFiles plugin files as get_plugins() keys them
     */
    public static function findProviderPluginFile(array $pluginFiles): ?string
    {
        foreach ($pluginFiles as $file) {
            if (is_string($file) && basename($file) === self::PROVIDER_PLUGIN_BASENAME) {
                return $file;
            }
        }

        return null;
    }

    public static function serveProtectedResource(): void
    {
        if (!self::isProviderReady()) {
            return;
        }

        $resource = rest_url(ltrim(self::ROUTE, '/'));
        $path     = (string) wp_parse_url(self::$originalUri, PHP_URL_PATH);

        if ($path !== (string) wp_parse_url(self::metadataUrl($resource), PHP_URL_PATH)) {
            return;
        }

        nocache_headers();
        header('Access-Control-Allow-Origin: *');
        wp_send_json(self::protectedResourceDocument($resource, home_url()));
    }

    /**
     * @param mixed $result
     * @param mixed $server
     * @param mixed $request
     *
     * @return mixed The unchanged dispatch result; the current user is set as a side effect.
     */
    public static function authenticateBearer($result, $server, $request)
    {
        if (
            $result !== null
            || is_user_logged_in()
            || !$request instanceof WP_REST_Request
            || self::ROUTE !== untrailingslashit($request->get_route())
            || !self::isProviderReady()
        ) {
            return $result;
        }

        $token = self::bearerToken((string) $request->get_header('Authorization'));
        if ($token === null) {
            return $result;
        }

        try {
            $claims = call_user_func(
                array(self::PROVIDER_JWT, 'decode'),
                $token,
                call_user_func(array(self::PROVIDER_SECRET, 'get_secret'))
            );
        } catch (Throwable $e) {
            return $result;
        }

        $userId = self::validAccessTokenUserId(
            $claims,
            get_rest_url(null, self::PROVIDER_AUDIENCE_ROUTE),
            home_url()
        );

        if (
            $userId === 0
            || !is_array(
                WP_Application_Passwords::get_user_application_password($userId, (string) $claims['app_pass_id'])
            )
        ) {
            return $result;
        }

        wp_set_current_user($userId);

        return $result;
    }

    /**
     * Point unauthenticated MCP clients at the Amelia protected-resource document (RFC 9728 §5.1).
     *
     * @param mixed $response
     * @param mixed $server
     * @param mixed $request
     *
     * @return mixed
     */
    public static function addWwwAuthenticate($response, $server, $request)
    {
        if (
            !$response instanceof WP_REST_Response
            || !$request instanceof WP_REST_Request
            || 401 !== (int) $response->get_status()
            || self::ROUTE !== untrailingslashit($request->get_route())
            || !self::isProviderReady()
        ) {
            return $response;
        }

        $response->header(
            'WWW-Authenticate',
            sprintf(
                'Bearer resource_metadata="%s", scope="mcp"',
                self::metadataUrl(rest_url(ltrim(self::ROUTE, '/')))
            )
        );

        return $response;
    }

    /**
     * Trust the Client ID Metadata Documents of known MCP clients, so they connect without the admin
     * editing the provider's callback list. Only the exact client_id URL on its own host is trusted;
     * redirect URIs come from the client's document. claude.ai is built into the provider, ChatGPT
     * matches the provider's default callbacks, and Grok Build signs in with Cursor's client.
     *
     * @param mixed $publishers
     *
     * @return array<string, mixed>
     */
    public static function addTrustedPublishers($publishers): array
    {
        $publishers = is_array($publishers) ? $publishers : array();

        /** @var mixed $clients */
        $clients = apply_filters('amelia_mcp_oauth_trusted_clients', self::defaultTrustedClients());

        foreach (is_array($clients) ? $clients : array() as $slug => $client) {
            if (
                !is_array($client)
                || empty($client['client_ids'])
                || !is_array($client['client_ids'])
                || empty($client['host'])
                || !is_string($client['host'])
            ) {
                continue;
            }

            $publishers['amelia_' . $slug] = array(
                'client_ids' => array_values(array_filter($client['client_ids'], 'is_string')),
                'host'       => $client['host'],
            );
        }

        return $publishers;
    }

    /**
     * @return array<string, array{client_ids: string[], host: string}>
     */
    public static function defaultTrustedClients(): array
    {
        return array(
            'cursor' => array(
                'client_ids' => array('https://cursor.com/oauth/mcp-client.json'),
                'host'       => 'cursor.com',
            ),
        );
    }

    public static function metadataPath(string $resourcePath): string
    {
        return self::WELL_KNOWN_PREFIX . $resourcePath;
    }

    /**
     * Where the protected-resource document is served and advertised. It sits under the site's home,
     * so WordPress receives it on subdirectory installs too (the header carries the exact URL, so it
     * need not be the host-root RFC 9728 location).
     */
    public static function metadataUrl(string $resourceUrl): string
    {
        return home_url(self::metadataPath((string) wp_parse_url($resourceUrl, PHP_URL_PATH)));
    }

    /**
     * @return array<string, mixed>
     */
    public static function protectedResourceDocument(string $resource, string $authorizationServer): array
    {
        return array(
            'resource'                 => $resource,
            'authorization_servers'    => array($authorizationServer),
            'bearer_methods_supported' => array('header'),
            'scopes_supported'         => array('mcp'),
            'resource_name'            => 'Amelia Booking',
        );
    }

    public static function bearerToken(string $authorization): ?string
    {
        if (stripos($authorization, 'Bearer ') !== 0) {
            return null;
        }

        $token = trim(substr($authorization, 7));

        return $token === '' ? null : $token;
    }

    /**
     * The provider's own access-token checks: access tokens only (refresh tokens carry no audience),
     * issued by this site, for a user and Application Password. Signature and expiry are checked by
     * the provider's decoder; revocation of the Application Password by the caller.
     *
     * @param mixed $claims
     *
     * @return int The user ID, or 0 when the token is not acceptable.
     */
    public static function validAccessTokenUserId($claims, string $expectedAudience, string $expectedIssuer): int
    {
        if (
            !is_array($claims)
            || ($claims['aud'] ?? '') !== $expectedAudience
            || (string) ($claims['iss'] ?? '') !== $expectedIssuer
            || (string) ($claims['app_pass_id'] ?? '') === ''
        ) {
            return 0;
        }

        $userId = (int) ($claims['sub'] ?? 0);

        return $userId > 0 ? $userId : 0;
    }
}
