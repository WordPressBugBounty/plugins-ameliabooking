<?php

/**
 * @copyright © Melograno Ventures. All rights reserved.
 * @licence   See LICENCE.md for license details.
 */

namespace AmeliaBooking\Infrastructure\Services\Middleware;

use AmeliaBooking\Application\Common\Exceptions\AccessDeniedException;
use AmeliaBooking\Application\Services\Validation\ValidationService;
use AmeliaBooking\Domain\Services\Logger\LoggerInterface;
use AmeliaBooking\Domain\Services\Settings\SettingsService;

/**
 * Connects Google Calendar, Outlook, Mailchimp, Square, Stripe and Mollie through the Amelia middleware.
 *
 * The admin's browser opens the middleware with this site's admin-ajax URL and a one-time handoff ID.
 * After consent the middleware POSTs the token back, signed together with that URL and ID. The handoff
 * ID is stored here only for flows an authorized user started, and it can be used once, so a token can
 * neither be pushed into this site by someone else nor replayed.
 */
class MiddlewareConnectService
{
    public const CALLS = [
        'google'    => '/google-calendar/authorization/token',
        'outlook'   => '/outlook-calendar/authorization/token',
        'mailchimp' => '/mailchimp/authorization/token',
        'square'    => '/square/authorization/token',
        'stripe'    => '/stripe/authorization/token',
        'mollie'    => '/mollie/authorization/token',
    ];

    /** Matches the middleware's state lifetime. */
    private const HANDOFF_TTL = 600;

    /** Seconds a forwarded Square webhook's timestamp may differ from this site's clock. */
    public const SQUARE_WEBHOOK_TOLERANCE = 300;

    private const SQUARE_WEBHOOK_EVENT_TTL = 604800;

    private const HANDOFF_TRANSIENT = 'amelia_oauth_handoff_';

    private const SQUARE_WEBHOOK_TRANSIENT = 'amelia_sq_wh_';

    private const SQUARE_WEBHOOK_EVENTS_OPTION = 'amelia_square_webhook_events';

    private const SITE_TRANSIENT = 'amelia_middleware_site_';

    private const SITE_RETRY_TRANSIENT = 'amelia_middleware_site_retry_';

    /** @var SettingsService */
    private $settingsService;

    /** @var LoggerInterface */
    private $logger;

    public function __construct(SettingsService $settingsService, LoggerInterface $logger)
    {
        $this->settingsService = $settingsService;
        $this->logger          = $logger->channel(LoggerInterface::CHANNEL_APP);
    }

    /**
     * The URL the admin's browser opens to connect $provider. Who the account is for and where to return
     * stay on this site, keyed by the handoff ID.
     *
     * @param array<string, string> $options
     */
    public function getStartUrl(
        string $provider,
        string $middlewareUrl,
        ?int $providerId = null,
        ?string $returnUrl = null,
        array $options = []
    ): string {
        $handoff = bin2hex(random_bytes(32));

        set_transient(
            self::HANDOFF_TRANSIENT . $handoff,
            [
                'provider'   => $provider,
                'providerId' => $providerId ?: null,
                'returnUrl'  => $returnUrl ? (wp_validate_redirect($returnUrl, '') ?: null) : null,
                'options'    => $options,
            ],
            self::HANDOFF_TTL
        );

        $params = [
            'admin_ajax_url' => $this->getAdminAjaxUrl(),
            'handoff'        => $handoff,
        ] + $options;

        // The middleware connects Google, Outlook and Square only for a site it knows, so a cached
        // registration is not trusted here.
        $site = $this->getSiteCredentials($middlewareUrl, true);

        if ($site) {
            $params['site'] = $site['id'];
        }

        return $middlewareUrl . 'oauth/' . $provider . '/start?' . http_build_query($params);
    }

    /**
     * Checks the middleware's signed POST and returns the token with the context stored when the flow
     * started.
     *
     * @param mixed $accessToken
     * @param mixed $handoff
     * @param mixed $signature
     *
     * @return array{accessToken: string, providerId: ?int, returnUrl: ?string, options: array<string, string>}
     *
     * @throws AccessDeniedException
     */
    public function receiveToken(string $provider, $accessToken, $handoff, $signature): array
    {
        $accessToken = is_string($accessToken) ? wp_unslash($accessToken) : '';
        $handoff     = is_string($handoff) ? wp_unslash($handoff) : '';
        $signature   = is_string($signature) ? wp_unslash($signature) : '';

        if ($accessToken === '' || !$this->isSignedByMiddleware($provider, $handoff, $accessToken, $signature)) {
            throw new AccessDeniedException('Signature mismatch.');
        }

        $context = $this->takeHandoff($provider, $handoff);

        if ($context === null) {
            throw new AccessDeniedException('This connection was not started on this site or has expired.');
        }

        return ['accessToken' => $accessToken] + $context;
    }

    /**
     * Ends a flow the middleware reported as denied or failed. That redirect is unsigned, so it only
     * clears the handoff and tells where to send the admin back.
     *
     * @param mixed $handoff
     *
     * @return array{providerId: ?int, returnUrl: ?string, options: array<string, string>}
     */
    public function cancelHandoff(string $provider, $handoff): array
    {
        return $this->takeHandoff($provider, is_string($handoff) ? wp_unslash($handoff) : '')
            ?: ['providerId' => null, 'returnUrl' => null, 'options' => []];
    }

    /**
     * The admin-ajax URL the middleware delivers to and the signature covers. The scheme follows the site
     * URL rather than the current request, so the URL sent at the start matches the one checked at the end.
     */
    public function getAdminAjaxUrl(): string
    {
        return admin_url(
            'admin-ajax.php',
            is_ssl() || strpos((string)get_option('siteurl'), 'https://') === 0 ? 'https' : 'http'
        );
    }

    /**
     * Headers that identify this site on refresh and decrypt calls, so the middleware serves a token only
     * to the site that owns it. Empty when the site has no credentials yet.
     *
     * @return string[]
     */
    public function getSiteHeaders(string $middlewareUrl): array
    {
        $site = $this->getSiteCredentials($middlewareUrl);

        return $site ? ['X-Amelia-Site: ' . $site['id'] . '.' . $site['secret']] : [];
    }

    /**
     * Call when the middleware answered 401: it does not know these credentials any more, so the next
     * call registers them again.
     */
    public function forgetSite(string $middlewareUrl): void
    {
        delete_transient(self::SITE_TRANSIENT . md5($middlewareUrl));
        delete_transient(self::SITE_RETRY_TRANSIENT . md5($middlewareUrl));
    }

    /**
     * @param array<string, mixed> $fields
     *
     * @return array{status: int, body: array<string, mixed>|null}
     */
    public function post(string $middlewareUrl, string $path, array $fields): array
    {
        $send = function (?array $site) use ($middlewareUrl, $path, $fields) {
            return wp_remote_post(
                $middlewareUrl . $path,
                [
                    'timeout'     => 20,
                    'redirection' => 0,
                    'headers'     => $site ? ['X-Amelia-Site' => $site['id'] . '.' . $site['secret']] : [],
                    'body'        => $fields,
                ]
            );
        };

        $response = $send($this->getSiteCredentials($middlewareUrl));

        if ((int)wp_remote_retrieve_response_code($response) === 401) {
            $this->forgetSite($middlewareUrl);

            $response = $send($this->getSiteCredentials($middlewareUrl, true));
        }

        $body = json_decode((string)wp_remote_retrieve_body($response), true);

        return ['status' => (int)wp_remote_retrieve_response_code($response), 'body' => is_array($body) ? $body : null];
    }

    /**
     * Verifies a Square webhook forwarded by the middleware. The signature binds the callback to this
     * site's admin-ajax URL, the target route, the merchant ID, the event ID and a fresh timestamp, and
     * the merchant ID must match the Square account currently connected on this site.
     *
     * @param mixed $data
     * @param mixed $merchantId
     * @param mixed $eventId
     * @param mixed $timestamp
     * @param mixed $webhookSignature
     *
     * @return array{data: array<mixed>, eventId: string, merchantId: string, duplicate: bool}
     *
     * @throws AccessDeniedException
     */
    public function verifySquareWebhook(
        string $call,
        $data,
        $merchantId,
        $eventId,
        $timestamp,
        $webhookSignature,
        bool $allowDisconnected = false,
        ?int $now = null
    ): array {
        if (!is_array($data)) {
            throw new AccessDeniedException('Signature mismatch.');
        }

        $merchantId       = is_string($merchantId) ? $merchantId : '';
        $eventId          = is_string($eventId) ? $eventId : '';
        $webhookSignature = is_string($webhookSignature) ? $webhookSignature : '';
        $parsedTimestamp  = $this->parseWebhookTimestamp($timestamp);
        $dataJson         = json_encode($data);

        if (
            !self::isWebhookToken($merchantId)
            || !self::isWebhookToken($eventId)
            || $webhookSignature === ''
            || $parsedTimestamp === null
            || !is_string($dataJson)
            || !$this->isSquareWebhookSignedByMiddleware(
                $call,
                $merchantId,
                $eventId,
                $parsedTimestamp,
                $dataJson,
                $webhookSignature
            )
        ) {
            throw new AccessDeniedException('Signature mismatch.');
        }

        $currentTime = $now !== null ? $now : time();

        if (abs($currentTime - $parsedTimestamp) > self::SQUARE_WEBHOOK_TOLERANCE) {
            throw new AccessDeniedException('Webhook signature has expired.');
        }

        $paymentsSettings = $this->settingsService->getCategorySettings('payments');
        $squareSettings   = is_array($paymentsSettings)
            && isset($paymentsSettings['square'])
            && is_array($paymentsSettings['square'])
            ? $paymentsSettings['square']
            : [];
        $accessToken      = !empty($squareSettings['accessToken']) && is_array($squareSettings['accessToken'])
            ? $squareSettings['accessToken']
            : null;

        if ($accessToken === null) {
            if (!$allowDisconnected) {
                throw new AccessDeniedException('Square account is not connected.');
            }
        } else {
            $storedMerchantId = isset($accessToken['merchant_id']) && is_string($accessToken['merchant_id'])
                ? $accessToken['merchant_id']
                : '';

            if ($storedMerchantId === '' || !hash_equals($storedMerchantId, $merchantId)) {
                throw new AccessDeniedException('Square merchant mismatch.');
            }
        }

        return [
            'data'       => $data,
            'eventId'    => $eventId,
            'merchantId' => $merchantId,
            'duplicate'  => $this->isSquareWebhookProcessed($call, $eventId, $currentTime),
        ];
    }

    public function isSquareWebhookProcessed(string $call, string $eventId, ?int $now = null): bool
    {
        $key = $this->squareWebhookEventKey($call, $eventId);

        if (get_transient(self::SQUARE_WEBHOOK_TRANSIENT . $key)) {
            return true;
        }

        $events      = get_option(self::SQUARE_WEBHOOK_EVENTS_OPTION, []);
        $currentTime = $now !== null ? $now : time();

        return is_array($events)
            && isset($events[$key])
            && (is_int($events[$key]) || is_numeric($events[$key]))
            && (int)$events[$key] >= $currentTime - self::SQUARE_WEBHOOK_EVENT_TTL;
    }

    public function markSquareWebhookProcessed(string $call, string $eventId, ?int $now = null): void
    {
        $key         = $this->squareWebhookEventKey($call, $eventId);
        $currentTime = $now !== null ? $now : time();
        $events      = get_option(self::SQUARE_WEBHOOK_EVENTS_OPTION, []);

        if (!is_array($events)) {
            $events = [];
        }

        $cutoff = $currentTime - self::SQUARE_WEBHOOK_EVENT_TTL;
        foreach ($events as $storedKey => $timestamp) {
            if ((!is_int($timestamp) && !is_numeric($timestamp)) || (int)$timestamp < $cutoff) {
                unset($events[$storedKey]);
            }
        }

        $events[$key] = $currentTime;

        update_option(self::SQUARE_WEBHOOK_EVENTS_OPTION, $events, false);
        set_transient(self::SQUARE_WEBHOOK_TRANSIENT . $key, 1, self::SQUARE_WEBHOOK_EVENT_TTL);
    }

    /**
     * Kept apart so tests can stand in for the middleware's private key.
     */
    protected function isSignedByMiddleware(string $provider, string $handoff, string $accessToken, string $signature): bool
    {
        return ValidationService::verifyMiddlewareHandoff(
            self::CALLS[$provider],
            $this->getAdminAjaxUrl(),
            $handoff,
            $accessToken,
            $signature
        );
    }

    /**
     * Kept apart so tests can stand in for the middleware's private key.
     */
    protected function isSquareWebhookSignedByMiddleware(
        string $call,
        string $merchantId,
        string $eventId,
        int $timestamp,
        string $dataJson,
        string $signature
    ): bool {
        return ValidationService::verifyMiddlewareSquareWebhook(
            $call,
            $this->getAdminAjaxUrl(),
            $merchantId,
            $eventId,
            $timestamp,
            $dataJson,
            $signature
        );
    }

    /**
     * @param mixed $timestamp
     */
    private function parseWebhookTimestamp($timestamp): ?int
    {
        if (is_int($timestamp)) {
            return $timestamp > 0 ? $timestamp : null;
        }

        if (is_string($timestamp) && preg_match('/^\d{1,12}$/', $timestamp) === 1) {
            $parsed = (int)$timestamp;

            return $parsed > 0 ? $parsed : null;
        }

        return null;
    }

    private static function isWebhookToken(string $value): bool
    {
        return $value !== '' && strlen($value) <= 128 && preg_match('/[\x00-\x20\x7f]/', $value) === 0;
    }

    private function squareWebhookEventKey(string $call, string $eventId): string
    {
        return substr(hash('sha256', $call . "\n" . $eventId), 0, 32);
    }

    /**
     * @return array{providerId: ?int, returnUrl: ?string, options: array<string, string>}|null
     */
    private function takeHandoff(string $provider, string $handoff): ?array
    {
        if (!preg_match('/^[a-f0-9]{64}$/', $handoff)) {
            return null;
        }

        $context = get_transient(self::HANDOFF_TRANSIENT . $handoff);

        // Deleting decides which request gets the handoff when two arrive together.
        if (!is_array($context) || !delete_transient(self::HANDOFF_TRANSIENT . $handoff)) {
            return null;
        }

        if (($context['provider'] ?? null) !== $provider) {
            return null;
        }

        return [
            'providerId' => !empty($context['providerId']) ? (int)$context['providerId'] : null,
            'returnUrl'  => !empty($context['returnUrl']) ? $context['returnUrl'] : null,
            'options'    => !empty($context['options']) && is_array($context['options']) ? $context['options'] : [],
        ];
    }

    /**
     * Credentials are derived from this install's secret, so every request computes the same pair and a
     * concurrent first call cannot leave the site with two identities. They are registered with each
     * middleware once, and again whenever $register asks for it.
     *
     * @param bool $register register even when a registration is cached or a retry is pending
     *
     * @return array{id: string, secret: string}|null
     */
    private function getSiteCredentials(string $middlewareUrl, bool $register = false): ?array
    {
        $installSecret = $this->settingsService->getSetting('activation', 'middlewareSecret');

        // Created when the plugin is activated or updated.
        if (empty($installSecret) || !is_string($installSecret)) {
            return null;
        }

        $site = [
            'id'     => substr(hash_hmac('sha256', 'site-id:' . $middlewareUrl, $installSecret), 0, 32),
            'secret' => hash_hmac('sha256', 'site-secret:' . $middlewareUrl, $installSecret),
        ];

        $key = md5($middlewareUrl);

        if (!$register && get_transient(self::SITE_TRANSIENT . $key) === $site['id']) {
            return $site;
        }

        // Do not ask again on every call after a failed registration.
        if (!$register && get_transient(self::SITE_RETRY_TRANSIENT . $key)) {
            return null;
        }

        $response = wp_remote_post(
            $middlewareUrl . 'sites',
            [
                'timeout'     => 10,
                'redirection' => 0,
                'body'        => ['site_id' => $site['id'], 'site_secret' => $site['secret']],
            ]
        );

        $status = wp_remote_retrieve_response_code($response);

        if ($status !== 200) {
            $this->logger->warning(
                'Middleware: site registration failed',
                [
                    'middlewareUrl' => $middlewareUrl,
                    'httpCode'      => $status,
                    'error'         => is_wp_error($response) ? $response->get_error_message() : null,
                ]
            );

            // Only a middleware that predates site credentials (404) waits an hour. Timeouts and server errors
            // retry soon: without credentials, tokens this site already owns cannot be refreshed or decrypted.
            set_transient(self::SITE_RETRY_TRANSIENT . $key, 1, $status === 404 ? HOUR_IN_SECONDS : MINUTE_IN_SECONDS);

            return null;
        }

        // Registration is idempotent, so losing this transient only costs one more request.
        set_transient(self::SITE_TRANSIENT . $key, $site['id'], WEEK_IN_SECONDS);

        return $site;
    }
}
