<?php

/**
 * @copyright © Melograno Ventures. All rights reserved.
 * @licence   See LICENCE.md for license details.
 */

namespace AmeliaBooking\Infrastructure\Services\Payment;

use AmeliaBooking\Domain\Services\Logger\LoggerInterface;
use AmeliaBooking\Infrastructure\Services\Middleware\MiddlewareConnectService;

abstract class PaymentConnectMiddlewareService
{
    public const DISCONNECTED = 1;

    public const NOT_BOUND = 2;

    public const FAILED = 0;

    protected LoggerInterface $logger;

    protected MiddlewareConnectService $connectService;

    public function __construct(LoggerInterface $logger, MiddlewareConnectService $connectService)
    {
        $this->logger         = $logger->channel(LoggerInterface::CHANNEL_PAYMENT);
        $this->connectService = $connectService;
    }

    abstract protected function getProvider(): string;

    public function getStartUrl(bool $testMode): string
    {
        return $this->connectService->getStartUrl(
            $this->getProvider(),
            AMELIA_MIDDLEWARE_URL,
            null,
            null,
            ['test_mode' => $testMode ? '1' : '0']
        );
    }

    /**
     * @param array<string, mixed> $fields
     *
     * @return array{status: int, body: array<string, mixed>|null}
     */
    protected function call(string $route, array $fields): array
    {
        $response = $this->connectService->post(AMELIA_MIDDLEWARE_URL, $this->getProvider() . '/' . $route, $fields);

        if ($response['status'] !== 200) {
            $this->logger->warning(
                ucfirst($this->getProvider()) . ' middleware ' . $route . ' failed',
                ['gateway' => $this->getProvider(), 'http_status' => $response['status']]
            );
        }

        return $response;
    }

    protected function getDisconnectResult(int $status): int
    {
        if ($status === 200) {
            return self::DISCONNECTED;
        }

        return $status === 403 ? self::NOT_BOUND : self::FAILED;
    }

    protected function getCacheKey(string $cipher): string
    {
        return 'amelia_' . $this->getProvider() . '_token_' . substr(sha1($cipher), 0, 16);
    }
}
