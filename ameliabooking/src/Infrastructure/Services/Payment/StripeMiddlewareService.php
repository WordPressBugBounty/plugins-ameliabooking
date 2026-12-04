<?php

/**
 * @copyright © Melograno Ventures. All rights reserved.
 * @licence   See LICENCE.md for license details.
 */

namespace AmeliaBooking\Infrastructure\Services\Payment;

/**
 * Class StripeMiddlewareService
 */
class StripeMiddlewareService extends PaymentConnectMiddlewareService
{
    private const TOKEN_CACHE_TTL = 604800;

    protected function getProvider(): string
    {
        return 'stripe';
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
            || empty($token['stripe_user_id']) || !is_string($token['stripe_user_id'])
            || empty($token['stripe_publishable_key']) || !is_string($token['stripe_publishable_key'])
            || !isset($token['livemode'])
        ) {
            return null;
        }

        return [
            'access_token'           => $token['access_token'],
            'stripe_user_id'         => $token['stripe_user_id'],
            'stripe_publishable_key' => $token['stripe_publishable_key'],
            'livemode'               => PaymentConnectLivemode::isLiveMode($token['livemode']),
        ];
    }

    /**
     * @param array<string, mixed> $connection
     */
    public function getAccessToken(array $connection): ?string
    {
        $cached = get_transient($this->getCacheKey($connection['access_token']));

        if (is_string($cached) && $cached !== '') {
            return $cached;
        }

        $response    = $this->call('decrypt', $this->getFields($connection));
        $accessToken = $response['body']['result']['access_token'] ?? null;

        if ($response['status'] !== 200 || !is_string($accessToken) || $accessToken === '') {
            return null;
        }

        set_transient($this->getCacheKey($connection['access_token']), $accessToken, self::TOKEN_CACHE_TTL);

        return $accessToken;
    }

    /**
     * @param array<string, mixed> $connection
     */
    public function disconnect(array $connection): int
    {
        $result = $this->getDisconnectResult($this->call('revoke', $this->getFields($connection))['status']);

        if ($result !== self::FAILED) {
            delete_transient($this->getCacheKey($connection['access_token']));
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
            'access_token'   => (string)$connection['access_token'],
            'stripe_user_id' => (string)($connection['stripe_user_id'] ?? ''),
            'livemode'       => PaymentConnectLivemode::isLiveMode($connection['livemode'] ?? false) ? '1' : '0',
        ];
    }
}
