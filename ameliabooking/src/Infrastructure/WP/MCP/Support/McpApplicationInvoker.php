<?php

/**
 * @copyright © Melograno Ventures. All rights reserved.
 * @licence   See LICENCE.md for license details.
 */

declare(strict_types=1);

namespace AmeliaBooking\Infrastructure\WP\MCP\Support;

use AmeliaBooking\Application\Controller\Controller;
use AmeliaBooking\Domain\Common\Exceptions\InvalidArgumentException;
use AmeliaBooking\Infrastructure\Common\Container;
use AmeliaBooking\Infrastructure\Common\Exceptions\NotFoundException;
use AmeliaVendor\Psr\Http\Message\ResponseInterface as Response;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use Throwable;
use WP_Error;

class McpApplicationInvoker
{
    /** @var Container|null */
    private static $container = null;

    /** @var string|null */
    private static $containerContextKey = null;

    /** @var bool */
    private static $isPinned = false;

    /** @var callable|null */
    private static $containerFactory = null;

    /**
     * Return a per-request memoized DI container scoped to the active WordPress blog and user ID.
     *
     * Because Pimple freezes `logged.in.user` and `domain.permissions.service` on first access,
     * keying by `blogId:userId` ensures the container is created only once per request while
     * automatically refreshing if `wp_set_current_user()` or `switch_to_blog()` changes context.
     *
     * @return Container
     */
    public static function getContainer(): Container
    {
        if (self::$isPinned && self::$container !== null) {
            return self::$container;
        }

        $contextKey = self::resolveContextKey();

        if (self::$container === null || self::$containerContextKey !== $contextKey) {
            if (self::$containerFactory !== null) {
                /** @var Container $container */
                $container = call_user_func(self::$containerFactory);
            } else {
                /** @var Container $container */
                $container = require AMELIA_PATH . '/src/Infrastructure/ContainerConfig/container.php';
            }

            self::$container           = $container;
            self::$containerContextKey = $contextKey;
        }

        return self::$container;
    }

    /**
     * Return the active container only if already built or backed by a test factory,
     * avoiding premature container construction during early WordPress boot hooks.
     */
    public static function peekContainer(): ?Container
    {
        if (self::$isPinned && self::$container !== null) {
            return self::$container;
        }

        $contextKey = self::resolveContextKey();

        if (self::$container !== null && self::$containerContextKey === $contextKey) {
            return self::$container;
        }

        if (self::$containerFactory !== null) {
            return self::getContainer();
        }

        return null;
    }

    /**
     * Clear the memoized container (hooked to `set_current_user` and `switch_blog`).
     */
    public static function resetContainer(): void
    {
        self::$container           = null;
        self::$containerContextKey = null;
        self::$isPinned            = false;
    }

    /**
     * Pin a specific container instance (e.g. in unit tests), or pass null to reset.
     *
     * @param Container|null $container
     */
    public static function setContainer(?Container $container): void
    {
        if ($container === null) {
            self::resetContainer();
            return;
        }

        self::$container           = $container;
        self::$containerContextKey = null;
        self::$isPinned            = true;
    }

    /**
     * Override the factory used to construct unpinned containers (for testing).
     *
     * @param callable|null $factory
     */
    public static function setContainerFactory(?callable $factory): void
    {
        self::$containerFactory = $factory;
        self::resetContainer();
    }

    /**
     * Route a request through the real Slim controller so that emitSuccessEvent()
     * fires naturally — triggering notifications and all post-booking integrations.
     *
     * @param class-string<Controller> $controllerClass Fully-qualified controller class name.
     * @param array<string, mixed>     $params          Request params: body for POST, query string for GET.
     * @param array<string, mixed>     $args            Route arguments (e.g. ['id' => 123] for path parameters).
     * @param string                   $method          HTTP method ('POST' or 'GET'). Defaults to 'POST'.
     * @return mixed|WP_Error The 'data' payload from the JSON response, or WP_Error on failure.
     */
    public static function invoke(
        string $controllerClass,
        array $params,
        array $args = array(),
        string $method = 'POST'
    ) {
        try {
            $container = static::getContainer();

            $serverRequestFactory = new ServerRequestFactory();
            $uri = 'http://127.0.0.1/';
            if ($method === 'GET' && $params !== array()) {
                $uri .= '?' . http_build_query($params);
            }

            $request = $serverRequestFactory->createServerRequest($method, $uri)
                ->withHeader('Content-Type', 'application/json');

            if ($method === 'GET') {
                $request = $request->withQueryParams($params);
            } else {
                $request = $request->withParsedBody($params);
            }

            $response = (new ResponseFactory())->createResponse();

            $controller = new $controllerClass($container);

            $wpdb         = isset($GLOBALS['wpdb']) && is_object($GLOBALS['wpdb']) ? $GLOBALS['wpdb'] : null;
            $prevSuppress = $wpdb !== null && method_exists($wpdb, 'suppress_errors')
                ? $wpdb->suppress_errors(true)
                : null;

            ob_start();
            try {
                /** @var Response $result */
                $result = $controller(
                    $request,
                    $response,
                    $args,
                    true // $validApiCall = true -> skips nonce validation
                );
            } finally {
                ob_end_clean();
                if ($wpdb !== null && $prevSuppress !== null && method_exists($wpdb, 'suppress_errors')) {
                    $wpdb->suppress_errors((bool) $prevSuppress);
                }
            }

            $statusCode = $result->getStatusCode();
            $decoded    = json_decode((string) $result->getBody(), true);

            if ($statusCode >= 400) {
                $message = self::resolveErrorMessage($decoded);
                $code    = $statusCode === 403 ? 'amelia_access_denied' : 'amelia_command_error';

                return new WP_Error($code, $message, array('status' => $statusCode));
            }

            return is_array($decoded) && isset($decoded['data']) ? $decoded['data'] : $decoded;
        } catch (InvalidArgumentException $e) {
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
            error_log('Amelia MCP command failed: ' . $e->getMessage());

            return new WP_Error(
                'amelia_invalid_request',
                sprintf(
                    /* translators: %s: reason the request was rejected */
                    __('Invalid request: %s', 'ameliabooking'),
                    $e->getMessage()
                ),
                array('status' => 400)
            );
        } catch (NotFoundException $e) {
            return new WP_Error(
                'amelia_not_found',
                __('Not found. Check the ID and try again.', 'ameliabooking'),
                array('status' => 404)
            );
        } catch (Throwable $e) {
            return self::commandFailed($e);
        }
    }

    /**
     * @param Throwable $e
     * @return WP_Error
     */
    public static function commandFailed(Throwable $e): WP_Error
    {
        // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
        error_log('Amelia MCP command failed: ' . $e->getMessage());

        return new WP_Error('amelia_command_error', __('Command failed.', 'ameliabooking'));
    }

    /**
     * Controllers put the message at the top level for command results, but under `data` for
     * access-denied and unhandled-exception responses.
     *
     * @param mixed $decoded
     */
    private static function resolveErrorMessage($decoded): string
    {
        if (is_array($decoded)) {
            if (isset($decoded['data']['message']) && is_string($decoded['data']['message']) && $decoded['data']['message'] !== '') {
                return $decoded['data']['message'];
            }

            if (isset($decoded['message']) && is_string($decoded['message']) && $decoded['message'] !== '') {
                return $decoded['message'];
            }
        }

        return __('Command failed.', 'ameliabooking');
    }

    private static function resolveContextKey(): string
    {
        $blogId = function_exists('get_current_blog_id') ? (int) get_current_blog_id() : 1;
        $userId = function_exists('get_current_user_id') ? (int) get_current_user_id() : 0;

        return $blogId . ':' . $userId;
    }
}
