<?php

/**
 * @copyright © Melograno Ventures. All rights reserved.
 * @licence   See LICENCE.md for license details.
 */

declare(strict_types=1);

namespace AmeliaBooking\Infrastructure\WP\MCP\Abilities\Coupon;

use AmeliaBooking\Application\Controller\Coupon\UpdateCouponStatusController;
use AmeliaBooking\Infrastructure\Common\Exceptions\NotFoundException;
use AmeliaBooking\Infrastructure\WP\MCP\Abilities\AbstractAmeliaAbility;
use AmeliaBooking\Infrastructure\WP\MCP\Support\McpApplicationInvoker;
use AmeliaBooking\Infrastructure\WP\MCP\Support\McpDataHelper;
use AmeliaBooking\Infrastructure\WP\MCP\Support\McpPermissions;
use WP_Error;

class UpdateCouponStatusAbility extends AbstractAmeliaAbility
{
    public function getName(): string
    {
        return 'amelia/update-coupon-status';
    }

    protected function getLabel(): string
    {
        return __('Update Coupon Status', 'ameliabooking');
    }

    protected function getDescription(): string
    {
        return __(
            'Use when the user wants to activate (enable) or deactivate (hide/disable) an existing coupon.' .
            ' Use amelia/list-coupons first to find the couponId, and confirm the change with the user before calling.',
            'ameliabooking'
        );
    }

    protected function getCategory(): string
    {
        return self::CATEGORY_WRITE;
    }

    protected function isIdempotent(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    protected function getInputSchema(): array
    {
        return array(
            'type'                 => 'object',
            'properties'           => array(
                'couponId' => array(
                    'type'        => 'integer',
                    'description' => 'Coupon ID (required). Use amelia/list-coupons to find IDs.',
                ),
                'status'   => array(
                    'type'        => 'string',
                    'enum'        => array('visible', 'hidden'),
                    'description' => '"visible" to activate the coupon, or "hidden" to deactivate it.',
                ),
            ),
            'required'             => array('couponId', 'status'),
            'additionalProperties' => false,
        );
    }

    /**
     * @return array<string, mixed>
     */
    protected function getOutputSchema(): array
    {
        return array(
            'type'       => 'object',
            'properties' => array(
                'couponId' => array('type' => 'integer'),
                'status'   => array('type' => 'string'),
                'updated'  => array('type' => 'boolean'),
            ),
        );
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>|WP_Error
     */
    public function execute(array $input)
    {
        $couponId = isset($input['couponId']) ? McpDataHelper::toInt($input['couponId']) : 0;
        $status   = isset($input['status']) ? sanitize_text_field(McpDataHelper::toString($input['status'])) : '';

        if ($couponId <= 0 || !in_array($status, array('visible', 'hidden'), true)) {
            return new WP_Error(
                'amelia_invalid_request',
                __('Valid couponId and status ("visible" or "hidden") are required.', 'ameliabooking'),
                array('status' => 400)
            );
        }

        try {
            McpApplicationInvoker::getContainer()
                ->get('domain.coupon.repository')
                ->getById($couponId);
        } catch (NotFoundException $e) {
            return new WP_Error(
                'amelia_not_found',
                sprintf(
                    /* translators: %d: coupon ID */
                    __('Coupon ID %d not found. Use amelia/list-coupons to find valid IDs.', 'ameliabooking'),
                    $couponId
                ),
                array('status' => 404)
            );
        }

        $result = McpApplicationInvoker::invoke(
            UpdateCouponStatusController::class,
            array('status' => $status),
            array('id' => $couponId)
        );

        if ($result instanceof WP_Error) {
            return $result;
        }

        return array(
            'couponId' => $couponId,
            'status'   => $status,
            'updated'  => true,
        );
    }

    public function checkPermission(): bool
    {
        return McpPermissions::canWriteCoupons();
    }
}
