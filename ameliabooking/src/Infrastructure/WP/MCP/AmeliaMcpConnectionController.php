<?php

/**
 * @copyright © Melograno Ventures. All rights reserved.
 * @licence   See LICENCE.md for license details.
 */

declare(strict_types=1);

namespace AmeliaBooking\Infrastructure\WP\MCP;

use AmeliaBooking\Infrastructure\WP\MCP\Support\McpDataHelper;
use WP_Application_Passwords;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/**
 * WordPress REST controller powering the Amelia AI & MCP connection screen:
 * - Exposes the canonical Amelia MCP endpoint URL and HTTPS / Application Password availability
 * - Generates 1-click WordPress Application Passwords tagged with Amelia's app_id
 * - Lists and revokes Amelia MCP Application Passwords for the current administrator
 */
class AmeliaMcpConnectionController
{
    public const REST_NAMESPACE = 'amelia-mcp/v1';

    /**
     * Dedicated UUIDv4 identifying Application Passwords minted from Amelia's AI & MCP screen.
     */
    public const APP_ID = '9d4a6e3c-7b21-4f8a-9c52-1a8f3e5b7d90';

    public static function registerRoutes(): void
    {
        register_rest_route(
            self::REST_NAMESPACE,
            '/connection',
            array(
                'methods'             => 'GET',
                'callback'            => array(static::class, 'getConnectionInfo'),
                'permission_callback' => array(static::class, 'checkListPasswordsPermission'),
            )
        );

        register_rest_route(
            self::REST_NAMESPACE,
            '/application-passwords',
            array(
                'methods'             => 'POST',
                'callback'            => array(static::class, 'createApplicationPassword'),
                'permission_callback' => array(static::class, 'checkCreatePasswordPermission'),
                'args'                => array(
                    'name' => array(
                        'type'     => 'string',
                        'required' => false,
                    ),
                ),
            )
        );

        register_rest_route(
            self::REST_NAMESPACE,
            '/application-passwords/(?P<uuid>[a-zA-Z0-9-]+)',
            array(
                'methods'             => 'DELETE',
                'callback'            => array(static::class, 'revokeApplicationPassword'),
                'permission_callback' => array(static::class, 'checkRevokePasswordPermission'),
            )
        );
    }

    public static function checkAdminPermission(): bool
    {
        if (!is_user_logged_in()) {
            return false;
        }

        return current_user_can('amelia_write_settings') || current_user_can('manage_options');
    }

    public static function checkListPasswordsPermission(): bool
    {
        return self::checkAdminAndAppPasswordCapability('list_app_passwords');
    }

    public static function checkCreatePasswordPermission(): bool
    {
        return self::checkAdminAndAppPasswordCapability('create_app_password');
    }

    public static function checkRevokePasswordPermission(): bool
    {
        return self::checkAdminAndAppPasswordCapability('delete_app_password');
    }

    private static function checkAdminAndAppPasswordCapability(string $capability): bool
    {
        if (!self::checkAdminPermission()) {
            return false;
        }

        $userId = get_current_user_id();
        if ($userId <= 0) {
            return false;
        }

        return current_user_can($capability, $userId);
    }

    /**
     * @return WP_REST_Response|WP_Error
     */
    public static function getConnectionInfo()
    {
        $user = wp_get_current_user();
        if ($user->ID <= 0) {
            return new WP_Error(
                'amelia_unauthorized',
                __('Authentication required.', 'ameliabooking'),
                array('status' => 401)
            );
        }

        $endpointUrl = rest_url('mcp/amelia-mcp-server');

        return new WP_REST_Response(
            array(
                'endpointUrl'           => $endpointUrl,
                'username'              => $user->user_login,
                'isHttps'               => is_ssl(),
                'appPasswordsAvailable' => function_exists('wp_is_application_passwords_available_for_user')
                    ? wp_is_application_passwords_available_for_user($user->ID)
                    : class_exists('WP_Application_Passwords'),
                'abilitiesAvailable'    => AmeliaMcpBootstrap::isAbilitiesApiAvailable(),
                'oauthProvider'         => AmeliaMcpOAuthBridge::providerSetup(),
                'passwords'             => self::getUserMcpPasswords((int) $user->ID),
            ),
            200
        );
    }

    /**
     * @param WP_REST_Request<array<string, mixed>> $request
     * @return WP_REST_Response|WP_Error
     */
    public static function createApplicationPassword(WP_REST_Request $request)
    {
        if (!class_exists('WP_Application_Passwords')) {
            return new WP_Error(
                'amelia_app_passwords_unavailable',
                __('WordPress Application Passwords are not available on this site.', 'ameliabooking'),
                array('status' => 400)
            );
        }

        $user = wp_get_current_user();
        if ($user->ID <= 0) {
            return new WP_Error(
                'amelia_unauthorized',
                __('Authentication required.', 'ameliabooking'),
                array('status' => 401)
            );
        }

        if (
            function_exists('wp_is_application_passwords_available_for_user')
            && !wp_is_application_passwords_available_for_user((int) $user->ID)
        ) {
            return new WP_Error(
                'amelia_app_passwords_unavailable',
                __('WordPress Application Passwords are not available for your user on this site.', 'ameliabooking'),
                array('status' => 400)
            );
        }

        $rawName = McpDataHelper::toString($request->get_param('name'));
        $label   = sanitize_text_field(trim($rawName));
        if ($label === '') {
            $label = 'Amelia MCP';
        }
        if (strlen($label) > 100) {
            $label = substr($label, 0, 100);
        }

        $created = WP_Application_Passwords::create_new_application_password(
            (int) $user->ID,
            array(
                'name'   => $label,
                'app_id' => self::APP_ID,
            )
        );

        if ($created instanceof WP_Error) {
            return $created;
        }

        $rawPassword     = $created[0];
        $passwordMeta    = $created[1];
        $formattedSecret = WP_Application_Passwords::chunk_password($rawPassword);
        $endpointUrl     = rest_url('mcp/amelia-mcp-server');

        $payload = self::buildConnectionPayload(
            $endpointUrl,
            (string) $user->user_login,
            $formattedSecret,
            self::projectPasswordMeta($passwordMeta)
        );

        return new WP_REST_Response($payload, 201);
    }

    /**
     * @param WP_REST_Request<array<string, mixed>> $request
     * @return WP_REST_Response|WP_Error
     */
    public static function revokeApplicationPassword(WP_REST_Request $request)
    {
        if (!class_exists('WP_Application_Passwords')) {
            return new WP_Error(
                'amelia_app_passwords_unavailable',
                __('WordPress Application Passwords are not available on this site.', 'ameliabooking'),
                array('status' => 400)
            );
        }

        $userId = get_current_user_id();
        $uuid   = sanitize_text_field(McpDataHelper::toString($request->get_param('uuid')));

        if ($userId <= 0 || $uuid === '') {
            return new WP_Error(
                'amelia_invalid_request',
                __('Valid application password UUID is required.', 'ameliabooking'),
                array('status' => 400)
            );
        }

        $existing = WP_Application_Passwords::get_user_application_password($userId, $uuid);
        $isOAuth  = $existing !== null && AmeliaMcpOAuthBridge::isOAuthSession($userId, $uuid);
        if ($existing === null || ($existing['app_id'] !== self::APP_ID && !$isOAuth)) {
            return new WP_Error(
                'amelia_not_found',
                __('Amelia MCP application password not found.', 'ameliabooking'),
                array('status' => 404)
            );
        }

        $deleted = WP_Application_Passwords::delete_application_password($userId, $uuid);
        if ($deleted instanceof WP_Error) {
            return $deleted;
        }

        if ($isOAuth) {
            AmeliaMcpOAuthBridge::forgetOAuthSession($userId, $uuid);
        }

        return new WP_REST_Response(
            array(
                'deleted'   => (bool) $deleted,
                'uuid'      => $uuid,
                'passwords' => self::getUserMcpPasswords($userId),
            ),
            200
        );
    }

    /**
     * Pure helper building ready-to-paste client configs and Cursor 1-click deeplink.
     *
     * @param array<string, mixed> $itemMeta
     * @return array<string, mixed>
     */
    public static function buildConnectionPayload(
        string $endpointUrl,
        string $username,
        string $formattedPassword,
        array $itemMeta
    ): array {
        $basicAuthHeader = 'Basic ' . base64_encode($username . ':' . $formattedPassword);

        $cursorServerConfig = array(
            'url'     => $endpointUrl,
            'headers' => array(
                'Authorization' => $basicAuthHeader,
            ),
        );
        $cursorConfigJson   = (string) wp_json_encode($cursorServerConfig, JSON_UNESCAPED_SLASHES);
        $cursorDeeplink     = 'cursor://anysphere.cursor-deeplink/mcp/install?name='
            . rawurlencode('amelia-booking')
            . '&config='
            . rawurlencode(base64_encode($cursorConfigJson));

        $cursorMcpJson = array(
            'mcpServers' => array(
                'amelia-booking' => $cursorServerConfig,
            ),
        );

        $claudeDesktopJson = array(
            'mcpServers' => array(
                'amelia-booking' => array(
                    'command' => 'npx',
                    'args'    => array(
                        '-y',
                        '@automattic/mcp-wordpress-remote@latest',
                    ),
                    'env'     => array(
                        'WP_API_URL'      => $endpointUrl,
                        'WP_API_USERNAME' => $username,
                        'WP_API_PASSWORD' => $formattedPassword,
                    ),
                ),
            ),
        );

        return array(
            'endpointUrl'       => $endpointUrl,
            'username'          => $username,
            'password'          => $formattedPassword,
            'basicAuthHeader'   => $basicAuthHeader,
            'cursorDeeplink'    => $cursorDeeplink,
            'cursorJson'        => (string) wp_json_encode($cursorMcpJson, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES),
            'claudeDesktopJson' => (string) wp_json_encode($claudeDesktopJson, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES),
            'item'              => $itemMeta,
        );
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public static function getUserMcpPasswords(int $userId): array
    {
        if (!class_exists('WP_Application_Passwords')) {
            return array();
        }

        $all    = WP_Application_Passwords::get_user_application_passwords($userId);
        $result = array();

        foreach ($all as $item) {
            $isOAuth = AmeliaMcpOAuthBridge::isOAuthSession($userId, McpDataHelper::toString($item['uuid']));
            if ($item['app_id'] !== self::APP_ID && !$isOAuth) {
                continue;
            }
            $result[] = self::projectPasswordMeta($item, $isOAuth);
        }

        usort($result, static function (array $a, array $b): int {
            return ($b['created'] ?? 0) <=> ($a['created'] ?? 0);
        });

        return $result;
    }

    /**
     * @param array<string, mixed> $item
     * @param bool $isOAuth the password backs an OAuth sign-in rather than a config Amelia generated
     * @return array{uuid: string, name: string, created: int|null, isOAuth: bool}
     */
    public static function projectPasswordMeta(array $item, bool $isOAuth = false): array
    {
        return array(
            'uuid'    => isset($item['uuid']) ? McpDataHelper::toString($item['uuid']) : '',
            'name'    => isset($item['name']) ? McpDataHelper::toString($item['name']) : '',
            'created' => isset($item['created']) && is_numeric($item['created']) ? (int) $item['created'] : null,
            'isOAuth' => $isOAuth,
        );
    }
}
