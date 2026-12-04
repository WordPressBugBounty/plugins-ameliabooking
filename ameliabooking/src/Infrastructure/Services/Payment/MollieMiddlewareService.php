<?php

/**
 * @copyright © Melograno Ventures. All rights reserved.
 * @licence   See LICENCE.md for license details.
 */

namespace AmeliaBooking\Infrastructure\Services\Payment;

/**
 * Class MollieMiddlewareService
 */
class MollieMiddlewareService extends PaymentConnectMiddlewareService
{
    private const TOKEN_EXPIRY_MARGIN = 300;

    protected function getProvider(): string
    {
        return 'mollie';
    }

    /**
     * @param array<string, mixed>|null $token
     *
     * @return array<string, mixed>|null
     */
    public static function parseConnection(?array $token): ?array
    {
        if (
            !is_array($token)
            || empty($token['access_token']) || !is_string($token['access_token'])
            || empty($token['refresh_token']) || !is_string($token['refresh_token'])
            || empty($token['organization_id']) || !is_string($token['organization_id'])
            || !isset($token['livemode'])
        ) {
            return null;
        }

        return [
            'access_token'    => $token['access_token'],
            'refresh_token'   => $token['refresh_token'],
            'organization_id' => $token['organization_id'],
            'livemode'        => PaymentConnectLivemode::isLiveMode($token['livemode']),
        ];
    }

    /**
     * @param array<string, mixed> $connection
     * @param callable             $onRotate
     */
    public function getAccessToken(array $connection, callable $onRotate): ?string
    {
        $cacheKey = $this->getCacheKey((string)$connection['refresh_token']);
        $cached   = get_transient($cacheKey);

        if (is_string($cached) && $cached !== '') {
            return $cached;
        }

        $response = $this->call('refresh', $this->getFields($connection));
        $result   = $response['body']['result'] ?? null;

        if ($response['status'] !== 200 || !is_array($result) || empty($result['access_token']) || !is_string($result['access_token'])) {
            return null;
        }

        if (!empty($result['refresh_token']) && is_string($result['refresh_token'])) {
            $onRotate($result['refresh_token']);

            $cacheKey = $this->getCacheKey($result['refresh_token']);
        }

        $expiresIn = !empty($result['expires_in']) ? (int)$result['expires_in'] : HOUR_IN_SECONDS;

        set_transient($cacheKey, $result['access_token'], max(MINUTE_IN_SECONDS, $expiresIn - self::TOKEN_EXPIRY_MARGIN));

        return $result['access_token'];
    }

    /**
     * @param array<string, mixed> $connection
     */
    public function disconnect(array $connection): int
    {
        $result = $this->getDisconnectResult($this->call('revoke', $this->getFields($connection))['status']);

        if ($result !== self::FAILED) {
            delete_transient($this->getCacheKey((string)$connection['refresh_token']));
        }

        return $result;
    }

    /**
     * @param array<string, mixed> $connection
     *
     * @return array<string, string>
     */
    private function getFields(array $connection): array
    {
        return [
            'refresh_token' => (string)($connection['refresh_token'] ?? ''),
            'livemode'      => PaymentConnectLivemode::isLiveMode($connection['livemode'] ?? false) ? '1' : '0',
        ];
    }
}
