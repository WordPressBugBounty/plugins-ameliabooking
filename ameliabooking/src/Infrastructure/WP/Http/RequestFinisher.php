<?php

/**
 * @copyright © Melograno Ventures. All rights reserved.
 * @licence   See LICENCE.md for license details.
 */

namespace AmeliaBooking\Infrastructure\WP\Http;

use AmeliaVendor\Psr\Http\Message\ResponseInterface;

/**
 * Class RequestFinisher
 *
 * Lets a webhook answer immediately and do its work afterwards.
 *
 * External calendar providers expect an acknowledgement within a few seconds and retry when they do not get one -
 * Graph eventually drops the subscription altogether, which silently stops two way sync until the renewal cron
 * recreates it. Fetching remote events, writing bookings and sending notifications cannot be done inside that
 * window, so the response is emitted first and the work runs on shutdown.
 *
 * @package AmeliaBooking\Infrastructure\WP\Http
 */
class RequestFinisher
{
    /** @var bool */
    private static $hasDeferredWork = false;

    /**
     * False where no client is waiting for a response (WP-CLI, cron), or where the shutdown action
     * the work would be queued on is already running.
     */
    public static function canDeferUntilAfterResponse(): bool
    {
        return PHP_SAPI !== 'cli' && !wp_doing_cron() && !did_action('shutdown');
    }

    /**
     * Run $work after the response has been sent to the client.
     *
     * Uses the WordPress shutdown action rather than a raw shutdown function so the work still runs before
     * wp_cache_close(), and Slim has emitted the response body by the time it fires.
     *
     * @param callable $work
     *
     * @return void
     */
    public static function deferUntilAfterResponse(callable $work): void
    {
        self::$hasDeferredWork = true;

        add_action(
            'shutdown',
            function () use ($work) {
                self::finishRequest();

                // Deferred work runs inside the shutdown sequence, where an uncaught throw is a fatal
                // rather than a failed request, and the client that would have seen the error is already
                // gone. Callers are expected to log their own failures with context; this is the last
                // resort that keeps one of them from taking the rest of shutdown down with it.
                try {
                    $work();
                } catch (\Throwable $e) {
                    error_log('Amelia: deferred post-response work failed: ' . $e->getMessage());
                }
            },
            1
        );
    }

    /**
     * Only php-fpm and LiteSpeed can close the connection before the deferred work runs. Elsewhere the client
     * takes the response as complete once it has the declared length, and "Connection: close" keeps it from
     * sending its next request down a connection that is still busy with that work.
     */
    public static function declareLengthIfDeferred(ResponseInterface $response): ResponseInterface
    {
        $bodySize = $response->getBody()->getSize();

        if (
            !self::$hasDeferredWork ||
            $bodySize === null ||
            $response->hasHeader('Content-Length') ||
            headers_sent() ||
            ob_get_length()
        ) {
            return $response;
        }

        // a compressed body has another length, so this one response goes out uncompressed
        if (
            self::isOn(ini_get('zlib.output_compression')) &&
            @ini_set('zlib.output_compression', '0') === false
        ) {
            return $response;
        }

        return $response
            ->withHeader('Content-Length', (string)$bodySize)
            ->withHeader('Connection', 'close');
    }

    /**
     * @param string|false $iniValue
     */
    private static function isOn($iniValue): bool
    {
        $value = strtolower((string)$iniValue);

        return $value === 'on' || (int)$value > 0;
    }

    /**
     * Send everything buffered so far and let the client go.
     *
     * @return void
     */
    public static function finishRequest(): void
    {
        // The client is gone once the response is flushed, so the remaining work must not be killed with it.
        ignore_user_abort(true);

        while (ob_get_level() > 0) {
            if (!@ob_end_flush()) {
                break;
            }
        }

        @flush();

        // Only php-fpm and LiteSpeed can actually close the connection early. Elsewhere the Content-Length
        // header set by the webhook controller is what tells the provider the response is complete.
        if (function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request();
        } elseif (function_exists('litespeed_finish_request')) {
            litespeed_finish_request();
        }
    }
}
