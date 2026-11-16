<?php

namespace AmeliaBooking\Infrastructure\WP\Integrations\WooCommerce;

/**
 * Class StarterWooCommerceService
 *
 * @package AmeliaBooking\Infrastructure\WP\Integrations\WooCommerce
 */
class StarterWooCommerceService extends AbstractWooCommerceService
{
    public static function init($settingsService): void
    {
    }

    public static function getPageUrl($appointmentData): string
    {
        return '';
    }

    public static function getPaymentLink($data, $price, $oldOrderId, $payFullPrice): array
    {
        return [];
    }

    public static function createWcOrder($productId, $appointmentData, $price, $oldOrderId, $customer)
    {
        return null;
    }

    public static function updateItemMetaData($orderId, $orderItemId, $reservation): void
    {
    }

    public static function orderItemMeta($item_id, $item, $order)
    {
    }

    public static function refund($order_id, $order_item_id, $amount, $refund_reason = '')
    {
        return ['error' => 'WooCommerce integration is not available on this site.'];
    }

    public static function getOrderAmount($order_id)
    {
        return null;
    }

    public static function getCacheData($orderId): ?array
    {
        return null;
    }

    public static function getIdForExistingOrNewProduct($postId)
    {
        return $postId;
    }

    public static function addToCart($data): bool
    {
        return false;
    }
}
