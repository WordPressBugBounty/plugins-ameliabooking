<?php

namespace AmeliaBooking\Infrastructure\WP\Integrations\WooCommerce;

use AmeliaBooking\Infrastructure\Common\Container;
use AmeliaBooking\Domain\Services\Settings\SettingsService;

/**
 * Class AbstractWooCommerceService
 *
 * @package AmeliaBooking\Infrastructure\WP\Integrations\WooCommerce
 */
abstract class AbstractWooCommerceService
{
    /** @var Container $container */
    public static $container;

    /** @var SettingsService $settingsService */
    public static $settingsService;

    public const AMELIA = 'ameliabooking';

    /**
     * Order meta key holding the ids of the payments Amelia created for this WooCommerce order.
     *
     * The link cannot rest on payments.wcOrderId alone: that is a WooCommerce id looked up in
     * Amelia's own tables, so an Amelia database imported without the WooCommerce orders it was
     * made with keeps order ids this WooCommerce has never issued — and hands out again from 1.
     * A fresh order then "finds" the imported payments of a stranger. This meta is written by
     * WooCommerce, where an import of Amelia's tables cannot reach it, and it survives a resumed
     * checkout: WooCommerce rebuilds an order's line items, never the order itself.
     */
    public const AMELIA_PAYMENT_IDS = '_amelia_payment_ids';

    /**
     * @param SettingsService $settingsService
     */
    abstract public static function init($settingsService): void;

    /**
     * @param Container $container
     */
    public static function setContainer($container): void
    {
        self::$container = $container;
    }

    /**
     * @param array $appointmentData
     *
     * @return string
     */
    abstract public static function getPageUrl($appointmentData): string;

    /**
     * Is WooCommerce enabled
     */
    public static function isEnabled(): bool
    {
        return class_exists('WooCommerce');
    }

    /**
     * Get product id from settings
     *
     * @return mixed
     */
    public static function getProductIdFromSettings()
    {
        return self::$settingsService->getCategorySettings('payments')['wc']['productId'];
    }

    /**
     * Get existing, or new created product id
     *
     * @param array $params
     *
     * @return array
     */
    public static function getAllProducts($params): array
    {
        $params = array_merge(['post_type' => 'product', 'posts_per_page' => -1], $params);

        $products = [];

        foreach (get_posts($params) as $product) {
            $products[] = [
                'id'   => $product->ID,
                'name' => $product->post_title,
            ];
        }

        return $products;
    }

    /**
     * Get initial products
     */
    public static function getInitialProducts(): array
    {
        $products = self::getAllProducts(
            [
                'posts_per_page' => 50,
            ]
        );

        $product = self::getAllProducts(
            [
                'include' => self::getProductIdFromSettings()
            ]
        );

        if ($product && !in_array($product[0]['id'], array_column($products, 'id'))) {
            $products[] = $product[0];
        }

        return $products;
    }

    /**
     * @param mixed $postId
     *
     * @return int|\WP_Error
     */
    abstract public static function getIdForExistingOrNewProduct($postId);

    /**
     * @param array $data
     *
     * @return bool
     */
    abstract public static function addToCart($data): bool;

    /**
     * @param int   $orderId
     * @param int   $orderItemId
     * @param array $reservation
     */
    abstract public static function updateItemMetaData($orderId, $orderItemId, $reservation): void;

    /**
     * @param int   $item_id
     * @param mixed $item
     * @param mixed $order
     */
    abstract public static function orderItemMeta($item_id, $item, $order);

    /**
     * @param mixed $orderId
     */
    abstract public static function getCacheData($orderId): ?array;

    /**
     * @param array $data
     * @param mixed $price
     * @param mixed $oldOrderId
     * @param mixed $payFullPrice
     *
     * @return array
     */
    abstract public static function getPaymentLink($data, $price, $oldOrderId, $payFullPrice): array;

    /**
     * @param mixed  $order_id
     * @param mixed  $order_item_id
     * @param mixed  $amount
     * @param string $refund_reason
     *
     * @return array|false
     */
    abstract public static function refund($order_id, $order_item_id, $amount, $refund_reason = '');

    /**
     * @param mixed $order_id
     *
     * @return float|null
     */
    abstract public static function getOrderAmount($order_id);

    /**
     * Ids of the payments Amelia has recorded on this order.
     *
     * @param \WC_Order $order
     */
    protected static function getStoredPaymentIds($order): array
    {
        $ids = $order->get_meta(self::AMELIA_PAYMENT_IDS);

        return is_array($ids) ? array_map('intval', $ids) : [];
    }

    /**
     * Whether a payment carrying this order id may still be read as that order's own.
     *
     * Only proof to the contrary counts: the order records the payments Amelia made for it, and
     * this one is not among them. An order from before that record was kept says nothing about
     * its payments, and is read the way it always was.
     *
     * This answers what a payment may be *shown* as, not what may be booked or cancelled for an
     * order — those go through getOrderPayments(), which also weighs whether a payment could have
     * existed before the order at all.
     *
     * @param int $wcOrderId
     * @param int $paymentId
     */
    public static function isPaymentLinkedToOrder($wcOrderId, $paymentId): bool
    {
        if (!function_exists('wc_get_order')) {
            return true;
        }

        $order = wc_get_order($wcOrderId);

        if (!($order instanceof \WC_Order) || !$paymentId) {
            return true;
        }

        $storedIds = self::getStoredPaymentIds($order);

        return !$storedIds || in_array((int)$paymentId, $storedIds, true);
    }
}
