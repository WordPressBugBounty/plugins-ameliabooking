<?php

/**
 * @copyright © Melograno Ventures. All rights reserved.
 * @licence   See LICENCE.md for license details.
 */

namespace AmeliaBooking\Infrastructure\Services\Payment;

use AmeliaBooking\Domain\Services\Logger\LoggerInterface;
use AmeliaBooking\Domain\Services\Settings\SettingsService;
use AmeliaBooking\Infrastructure\Services\Middleware\MiddlewareConnectService;

/**
 * Class SquareMiddlewareService
 */
class SquareMiddlewareService
{
    /**
     * @var string
     */
    private $middlewareApiUrl;

    /**
     * @var LoggerInterface
     */
    private $logger;

    /**
     * @var MiddlewareConnectService
     */
    private $connectService;

    /**
     * SquareMiddlewareService constructor.
     *
     * @param SettingsService $settingsService
     * @param LoggerInterface $logger
     * @param MiddlewareConnectService $connectService
     */
    public function __construct(
        SettingsService $settingsService,
        LoggerInterface $logger,
        MiddlewareConnectService $connectService
    ) {
        $squareSettings         = $settingsService->getCategorySettings('payments')['square'];
        $this->middlewareApiUrl = $squareSettings['testMode'] ?
            'https://middleware-dev.wpamelia.com/' : AMELIA_MIDDLEWARE_URL;
        $this->logger           = $logger->channel(LoggerInterface::CHANNEL_PAYMENT);
        $this->connectService   = $connectService;
    }

    /**
     *
     * @return array|null
     *
     * @throws \Exception
     */
    public function decrypt($savedAccessToken): ?array
    {
        $ch = curl_init($this->middlewareApiUrl . 'square/decrypt');

        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);

        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, 'POST');

        curl_setopt($ch, CURLOPT_HTTPHEADER, $this->connectService->getSiteHeaders($this->middlewareApiUrl));

        curl_setopt(
            $ch,
            CURLOPT_POSTFIELDS,
            [
                'access_token'  => $savedAccessToken['access_token'],
                'refresh_token' => $savedAccessToken['refresh_token']
            ]
        );

        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);

        if ($httpCode === 401) {
            $this->connectService->forgetSite($this->middlewareApiUrl);
        }

        if (!$response || $httpCode !== 200) {
            $this->logger->error(
                'Square access token decrypt failed',
                [
                    'gateway'     => 'square',
                    'curl_error'  => curl_error($ch),
                    'http_status' => $httpCode,
                ]
            );

            return null;
        }

        $response = json_decode($response, true);

        set_transient(
            'amelia_square_access_token',
            ['access_token' => $response['result']['access_token'], 'refresh_token' => $response['result']['refresh_token']],
            604800
        );

        return $response['result'];
    }

    /**
     *
     * @return array
     *
     * @throws \Exception
     */
    public function getAccessToken($savedAccessToken)
    {
        $accessToken = get_transient('amelia_square_access_token');
        if ($accessToken === false) {
            $accessToken = $this->decrypt($savedAccessToken);
        }
        return $accessToken;
    }

    /**
     *
     * @return boolean
     *
     * @throws \Exception
     */
    public function disconnectAccount($savedAccessToken, $testMode)
    {
        $accessToken = $this->getAccessToken($savedAccessToken);

        $ch = curl_init($this->middlewareApiUrl . 'square/revoke?testMode=' . $testMode);

        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);

        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, 'POST');

        curl_setopt(
            $ch,
            CURLOPT_POSTFIELDS,
            [
                'access_token' => $accessToken['access_token'],
            ]
        );

        $response = curl_exec($ch);

        return true;
    }


    /**
     *
     * @param string $savedAccessToken
     * @param bool $testMode
     *
     * @return array|null
     *
     * @throws \Exception
     */
    public function refreshAccessToken($savedAccessToken, $testMode): ?array
    {
        $accessToken = $this->getAccessToken($savedAccessToken);

        if (empty($accessToken['refresh_token'])) {
            return null;
        }

        $ch = curl_init($this->middlewareApiUrl . 'square/refresh?testMode=' . $testMode);

        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);

        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, 'POST');

        curl_setopt($ch, CURLOPT_HTTPHEADER, $this->connectService->getSiteHeaders($this->middlewareApiUrl));

        curl_setopt(
            $ch,
            CURLOPT_POSTFIELDS,
            [
                'refresh_token' => $accessToken['refresh_token'],
            ]
        );

        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);

        if ($httpCode === 401) {
            $this->connectService->forgetSite($this->middlewareApiUrl);
        }

        if ($response && $httpCode === 200) {
            $response = json_decode($response, true);
        } else {
            $this->logger->error(
                'Square access token refresh failed',
                [
                    'gateway' => 'square',
                    'curl_error' => curl_error($ch),
                    'http_status' => $httpCode,
                ]
            );

            $response = null;
        }

        return $response;
    }

    public function getAuthUrl(): string
    {
        return $this->connectService->getStartUrl('square', $this->middlewareApiUrl);
    }
}
