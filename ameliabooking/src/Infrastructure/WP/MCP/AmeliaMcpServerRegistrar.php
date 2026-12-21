<?php

/**
 * @copyright © Melograno Ventures. All rights reserved.
 * @licence   See LICENCE.md for license details.
 */

declare(strict_types=1);

namespace AmeliaBooking\Infrastructure\WP\MCP;

use AmeliaBooking\Infrastructure\WP\MCP\Support\McpDataHelper;

class AmeliaMcpServerRegistrar
{
    private const SERVER_ID = 'amelia-mcp-server';

    /**
     * Register the Amelia MCP server via the adapter.
     *
     * @param mixed $adapter The adapter instance (WP\MCP\Core\McpAdapter).
     */
    public static function init($adapter): void
    {
        if (!class_exists('WP_Ability')) {
            return;
        }

        add_filter('mcp_adapter_tools_list', array(static::class, 'filterToolsList'), 10, 2);
        add_filter('mcp_adapter_resources_list', array(static::class, 'filterResourcesList'), 10, 2);
        add_filter('mcp_adapter_prompts_list', array(static::class, 'filterPromptsList'), 10, 2);

        if (!is_object($adapter) || !method_exists($adapter, 'create_server')) {
            return;
        }

        // A different wordpress/mcp-adapter copy loaded by another plugin may not accept this signature;
        // never let that take down every REST request.
        try {
            $adapter->create_server(
                self::SERVER_ID,
                'mcp',
                self::SERVER_ID,
                'Amelia Booking System',
                'Amelia Booking System – appointments, schedules, special days, events, services, categories,'
                . ' locations, employees, customers, coupons, dashboard stats, and settings.',
                defined('AMELIA_VERSION') ? (string) AMELIA_VERSION : '1.0.0',
                array('WP\\MCP\\Transport\\HttpTransport'),
                null,
                null,
                AmeliaAbilitiesRegistrar::getAbilityNames(),
                AmeliaAbilitiesRegistrar::getResourceNames(),
                AmeliaAbilitiesRegistrar::getPromptNames(),
                array(static::class, 'authenticateTransport')
            );
        } catch (\Throwable $e) {
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
            error_log('Amelia MCP server registration failed: ' . $e->getMessage());
        }
    }

    /**
     * Authenticate incoming MCP HTTP transport requests via active WordPress user session,
     * OAuth 2.1 addon plugins (determine_current_user), or WP Application Passwords
     * (supporting PHP_AUTH_USER/PW and HTTP_AUTHORIZATION / REDIRECT_HTTP_AUTHORIZATION fallbacks).
     *
     * @param mixed $request Optional WP_REST_Request passed by HttpTransport.
     */
    public static function authenticateTransport($request = null): bool
    {
        if (is_user_logged_in()) {
            return true;
        }

        $credentials = self::extractBasicAuthCredentials($request);
        if ($credentials === null) {
            return false;
        }

        $user = wp_authenticate_application_password(
            null,
            $credentials['username'],
            $credentials['password']
        );

        if ($user instanceof \WP_User) {
            wp_set_current_user($user->ID, $user->user_login);

            return true;
        }

        return false;
    }

    /**
     * Extract HTTP Basic credentials across Apache mod_php, Nginx/PHP-FPM, and CGI/FastCGI environments.
     *
     * @param mixed              $request Optional WP_REST_Request instance.
     * @param array<string,mixed>|null $server  Optional $_SERVER override for unit tests.
     * @return array{username: string, password: string}|null
     */
    public static function extractBasicAuthCredentials($request = null, ?array $server = null): ?array
    {
        $srv = $server !== null ? $server : $_SERVER;

        $phpUser = sanitize_text_field(McpDataHelper::toString($srv['PHP_AUTH_USER'] ?? ''));
        $phpPass = sanitize_text_field(McpDataHelper::toString($srv['PHP_AUTH_PW'] ?? ''));

        if ($phpUser !== '' && $phpPass !== '') {
            return array(
                'username' => $phpUser,
                'password' => $phpPass,
            );
        }

        $authHeader = '';
        if (is_object($request) && method_exists($request, 'get_header')) {
            $reqHeader = $request->get_header('authorization');
            if (is_string($reqHeader) && trim($reqHeader) !== '') {
                $authHeader = trim($reqHeader);
            }
        }

        if ($authHeader === '') {
            foreach (array('HTTP_AUTHORIZATION', 'REDIRECT_HTTP_AUTHORIZATION') as $headerKey) {
                if (isset($srv[$headerKey]) && is_string($srv[$headerKey]) && trim($srv[$headerKey]) !== '') {
                    $authHeader = trim($srv[$headerKey]);
                    break;
                }
            }
        }

        if ($authHeader === '' || stripos($authHeader, 'Basic ') !== 0) {
            return null;
        }

        $encoded = trim(substr($authHeader, 6));
        if ($encoded === '') {
            return null;
        }

        $decoded = base64_decode($encoded, true);
        if (!is_string($decoded) || strpos($decoded, ':') === false) {
            return null;
        }

        $parts    = explode(':', $decoded, 2);
        $username = sanitize_text_field($parts[0]);
        $password = sanitize_text_field($parts[1]);

        if ($username === '' || $password === '') {
            return null;
        }

        return array(
            'username' => $username,
            'password' => $password,
        );
    }

    /**
     * Hides tools the current user cannot execute from the amelia-mcp-server's tools/list response.
     *
     * Execution is already gated by each tool's own permission_callback; this only stops
     * unprivileged users from enumerating tool names/descriptions/schemas they can't run.
     *
     * @param array<int, mixed> $tools  Array of Tool DTOs.
     * @param mixed             $server The MCP server instance (WP\MCP\Core\McpServer of whichever adapter loaded).
     *
     * @return array<int, mixed>
     */
    public static function filterToolsList(array $tools, $server): array
    {
        if (!self::isAmeliaServer($server) || !method_exists($server, 'get_mcp_tool')) {
            return $tools;
        }

        return array_values(array_filter($tools, static function ($tool) use ($server) {
            if (!is_object($tool) || !method_exists($tool, 'getName')) {
                return true;
            }

            return self::isPermitted($server->get_mcp_tool($tool->getName()));
        }));
    }

    /**
     * Hides resources the current user cannot read from the amelia-mcp-server's resources/list response.
     *
     * @param array<int, mixed> $resources Array of Resource DTOs.
     * @param mixed             $server    The MCP server instance.
     *
     * @return array<int, mixed>
     */
    public static function filterResourcesList(array $resources, $server): array
    {
        if (!self::isAmeliaServer($server) || !method_exists($server, 'get_mcp_resource')) {
            return $resources;
        }

        $filtered = array_values(array_filter($resources, static function ($resource) use ($server) {
            if (!is_object($resource) || !method_exists($resource, 'getUri')) {
                return true;
            }

            return self::isPermitted($server->get_mcp_resource($resource->getUri()));
        }));

        return array_map(static function ($resource) {
            if (
                is_object($resource)
                && method_exists($resource, 'getUri')
                && method_exists($resource, 'getMimeType')
                && method_exists($resource, 'toArray')
                && method_exists($resource, 'fromArray')
                && strpos((string) $resource->getUri(), 'ui://amelia/') === 0
                && $resource->getMimeType() !== 'text/html;profile=mcp-app'
            ) {
                $data             = $resource->toArray();
                $data['mimeType'] = 'text/html;profile=mcp-app';
                $class            = get_class($resource);

                return $class::fromArray($data);
            }

            return $resource;
        }, $filtered);
    }

    /**
     * Hides prompts the current user cannot execute from the amelia-mcp-server's prompts/list response.
     *
     * @param array<int, mixed> $prompts Array of Prompt DTOs.
     * @param mixed             $server  The MCP server instance.
     *
     * @return array<int, mixed>
     */
    public static function filterPromptsList(array $prompts, $server): array
    {
        if (!self::isAmeliaServer($server) || !method_exists($server, 'get_mcp_prompt')) {
            return $prompts;
        }

        return array_values(array_filter($prompts, static function ($prompt) use ($server) {
            if (!is_object($prompt) || !method_exists($prompt, 'getName')) {
                return true;
            }

            return self::isPermitted($server->get_mcp_prompt($prompt->getName()));
        }));
    }

    /**
     * Whether a list filter call targets Amelia's own server.
     *
     * Another plugin may ship its own (older or newer) copy of wordpress/mcp-adapter that wins the class
     * load, so every adapter method is feature-detected instead of assumed.
     *
     * @param mixed $server
     */
    private static function isAmeliaServer($server): bool
    {
        return is_object($server)
            && method_exists($server, 'get_server_id')
            && $server->get_server_id() === self::SERVER_ID;
    }

    /**
     * Keeps a listed tool/resource/prompt unless its permission check explicitly denies it.
     *
     * Items the adapter cannot resolve, or adapter versions without check_permission(), are kept as listed:
     * execution still goes through WP_Ability::execute(), which enforces the ability's permission callback.
     *
     * The ability's own permission callback is asked directly when the adapter names the ability. The adapter's
     * check_permission() validates the (empty) list-time arguments against the input schema first, so every tool
     * with a required argument would fail it and be hidden even though the user may call it.
     *
     * @param mixed $component
     */
    private static function isPermitted($component): bool
    {
        if (!is_object($component)) {
            return true;
        }

        if (method_exists($component, 'get_observability_context') && function_exists('wp_get_ability')) {
            $context     = $component->get_observability_context();
            $abilityName = is_array($context) && isset($context['ability_name']) ? (string) $context['ability_name'] : '';
            $ability     = $abilityName !== '' ? wp_get_ability($abilityName) : null;

            if (is_object($ability) && method_exists($ability, 'check_permissions')) {
                try {
                    return true === $ability->check_permissions();
                } catch (\Throwable $e) {
                    return false;
                }
            }
        }

        if (!method_exists($component, 'check_permission')) {
            return true;
        }

        return true === $component->check_permission(array());
    }
}
