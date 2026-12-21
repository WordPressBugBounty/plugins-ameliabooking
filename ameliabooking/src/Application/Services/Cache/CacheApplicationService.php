<?php

namespace AmeliaBooking\Application\Services\Cache;

use AmeliaBooking\Application\Services\Payment\PaymentApplicationService;
use AmeliaBooking\Domain\Entity\Cache\Cache;
use AmeliaBooking\Domain\ValueObjects\String\PaymentType;
use AmeliaBooking\Infrastructure\Common\Exceptions\QueryExecutionException;
use AmeliaBooking\Infrastructure\Common\Container;
use AmeliaBooking\Infrastructure\Repository\Cache\CacheRepository;
use AmeliaBooking\Infrastructure\WP\Integrations\WooCommerce\AbstractWooCommerceService;
use InvalidArgumentException;

/**
 * Class CacheApplicationService
 *
 * @package AmeliaBooking\Application\Services\Cache
 */
class CacheApplicationService
{
    /**
     * @var Container
     */
    private $container;

    /**
     * CacheApplicationService constructor.
     *
     * @param Container $container
     *
     * @throws InvalidArgumentException
     */
    public function __construct(Container $container)
    {
        $this->container = $container;
    }

    /**
     * @param string $name
     *
     * @return array|null
     *
     * @throws QueryExecutionException
     */
    public function getCacheByName($name): ?array
    {
        $cache = $this->findByName($name);

        $type = explode('_', $name)[2] ?? null;

        if ($cache && $cache->getData()) {
            /** @var PaymentApplicationService $paymentAS */
            $paymentAS = $this->container->get('application.payment.service');

            if ($type && $paymentAS->settleMollieReturn($type, $cache)) {
                $cache = $this->findByName($name);

                if (!$cache) {
                    return null;
                }
            }

            $cacheData = json_decode($cache->getData()->getValue(), true);

            if (is_array($cacheData)) {
                if (!empty($cacheData['molliePaymentId']) && empty($cacheData['paymentMethod'])) {
                    $cacheData['paymentMethod'] = PaymentType::MOLLIE;
                }

                unset($cacheData['molliePaymentId']);
            }

            return $this->withNonce(apply_filters('amelia_mollie_cache_data_filter', $cacheData));
        }

        return null;
    }

    /**
     * @param string $name
     *
     * @return Cache|null
     *
     * @throws QueryExecutionException
     */
    private function findByName($name): ?Cache
    {
        /** @var CacheRepository $cacheRepository */
        $cacheRepository = $this->container->get('domain.cache.repository');

        return ($data = explode('_', $name)) && isset($data[0], $data[1]) ?
            $cacheRepository->getByIdAndName($data[0], $data[1]) : null;
    }

    /**
     * @param string $name
     *
     * @return array|null
     */
    public function getWcCacheByName($name)
    {
        /** @var AbstractWooCommerceService $wooCommerceService */
        $wooCommerceService = $this->container->get('infrastructure.woocommerce.service');

        $cacheData = ($data = explode('_', $name)) && isset($data[0], $data[1]) ?
            $wooCommerceService::getCacheData($data[0]) : null;
        return $this->withNonce(apply_filters('amelia_woocommerce_cache_data_filter', $cacheData));
    }

    /**
     * The page that restores the cache is reached after a redirect from the payment gateway, so the nonce the
     * booking request handed back is long gone. Mint a new one here - this runs while rendering the page for the
     * returning visitor, so it is valid for the requests the restored form fires (i.e. "/bookings/success").
     *
     * @param array|null $cacheData
     *
     * @return array|null
     */
    private function withNonce($cacheData)
    {
        if (!is_array($cacheData)) {
            return $cacheData;
        }

        $cacheData['wpAmeliaNonce'] = wp_create_nonce('ajax-nonce');

        return $cacheData;
    }
}
