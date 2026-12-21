<?php

/**
 * @copyright © Melograno Ventures. All rights reserved.
 * @licence   See LICENCE.md for license details.
 */

declare(strict_types=1);

namespace AmeliaBooking\Infrastructure\WP\MCP\Abilities\Coupon;

use AmeliaBooking\Application\Controller\Coupon\GetCouponsController;
use AmeliaBooking\Infrastructure\WP\MCP\Abilities\AbstractAmeliaAbility;
use AmeliaBooking\Infrastructure\WP\MCP\Support\McpApplicationInvoker;
use AmeliaBooking\Infrastructure\WP\MCP\Support\McpDataHelper;
use AmeliaBooking\Infrastructure\WP\MCP\Support\McpPermissions;
use WP_Error;

class ListCouponsAbility extends AbstractAmeliaAbility
{
    public function getName(): string
    {
        return 'amelia/list-coupons';
    }

    protected function getLabel(): string
    {
        return __('List Coupons', 'ameliabooking');
    }

    protected function getDescription(): string
    {
        return __(
            'Use when the user asks about discount coupons, promo codes, redemptions, or active promotions.' .
            ' Returns coupons with IDs, codes, percentage/fixed discounts, usage counts, validity dates, and scope.' .
            ' Results are paginated (use page and limit; default 25 per page) and filterable by code search or entity IDs.',
            'ameliabooking'
        );
    }

    protected function getCategory(): string
    {
        return self::CATEGORY_READ;
    }

    /**
     * @return array<string, mixed>
     */
    protected function getInputSchema(): array
    {
        return array(
            'type'                 => 'object',
            'default'              => array(),
            'properties'           => array(
                'limit'    => array(
                    'type'        => 'integer',
                    'minimum'     => 1,
                    'maximum'     => 500,
                    'description' => 'Number of coupons per page (default 25, max 500). Use with page for pagination.',
                ),
                'page'     => array(
                    'type'        => 'integer',
                    'minimum'     => 1,
                    'description' => 'Page number for pagination (default 1).',
                ),
                'search'   => array(
                    'type'        => 'string',
                    'description' => 'Search coupons by code (case-insensitive substring match).',
                ),
                'services' => array(
                    'type'        => 'array',
                    'items'       => array('type' => 'integer'),
                    'description' => 'Filter coupons applicable to these service IDs.',
                ),
                'events'   => array(
                    'type'        => 'array',
                    'items'       => array('type' => 'integer'),
                    'description' => 'Filter coupons applicable to these event IDs.',
                ),
                'packages' => array(
                    'type'        => 'array',
                    'items'       => array('type' => 'integer'),
                    'description' => 'Filter coupons applicable to these package IDs.',
                ),
            ),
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
                'coupons'       => array(
                    'type'  => 'array',
                    'items' => array(
                        'type'       => 'object',
                        'properties' => array(
                            'id'             => array('type' => 'integer', 'description' => 'Coupon ID'),
                            'code'           => array('type' => 'string'),
                            'couponType'     => array(
                                'type'        => 'string',
                                'enum'        => array('percentage', 'fixed', 'combined'),
                                'description' => 'Discount mode derived from discount vs deduction values',
                            ),
                            'discount'       => array('type' => 'number', 'description' => 'Percentage discount (0–100)'),
                            'deduction'      => array('type' => 'number', 'description' => 'Fixed monetary discount'),
                            'limit'          => array('type' => 'integer', 'description' => 'Total usage cap (0 = unlimited)'),
                            'customerLimit'  => array('type' => 'integer', 'description' => 'Per-customer usage cap (0 = unlimited)'),
                            'used'           => array('type' => 'integer', 'description' => 'Times redeemed so far'),
                            'status'         => array('type' => 'string', 'description' => '"visible" (active) or "hidden" (inactive)'),
                            'startDate'      => array('type' => array('string', 'null'), 'description' => 'YYYY-MM-DD'),
                            'expirationDate' => array('type' => array('string', 'null'), 'description' => 'YYYY-MM-DD'),
                            'allServices'    => array('type' => 'boolean'),
                            'allEvents'      => array('type' => 'boolean'),
                            'allPackages'    => array('type' => 'boolean'),
                            'serviceIds'     => array('type' => 'array', 'items' => array('type' => 'integer')),
                            'eventIds'       => array('type' => 'array', 'items' => array('type' => 'integer')),
                            'packageIds'     => array('type' => 'array', 'items' => array('type' => 'integer')),
                        ),
                    ),
                ),
                'filteredCount' => array('type' => 'integer'),
                'totalCount'    => array('type' => 'integer'),
            ),
        );
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>|WP_Error
     */
    public function execute(array $input)
    {
        $params = McpDataHelper::getListPaginationParams($input);

        $search = isset($input['search']) ? sanitize_text_field(McpDataHelper::toString($input['search'])) : '';
        if ($search !== '') {
            $params['search'] = $search;
        }
        $services = isset($input['services']) ? McpDataHelper::toPositiveIntList($input['services']) : array();
        if ($services !== array()) {
            $params['services'] = $services;
        }
        $events = isset($input['events']) ? McpDataHelper::toPositiveIntList($input['events']) : array();
        if ($events !== array()) {
            $params['events'] = $events;
        }
        $packages = isset($input['packages']) ? McpDataHelper::toPositiveIntList($input['packages']) : array();
        if ($packages !== array()) {
            $params['packages'] = $packages;
        }

        $data = McpApplicationInvoker::invoke(
            GetCouponsController::class,
            $params,
            array(),
            'GET'
        );

        if ($data instanceof WP_Error) {
            return $data;
        }

        $data    = is_array($data) ? $data : array();
        $coupons = self::projectCoupons(isset($data['coupons']) ? $data['coupons'] : array());

        return array(
            'coupons'       => $coupons,
            'filteredCount' => isset($data['filteredCount']) ? McpDataHelper::toInt($data['filteredCount']) : count($coupons),
            'totalCount'    => isset($data['totalCount']) ? McpDataHelper::toInt($data['totalCount']) : count($coupons),
        );
    }

    public function checkPermission(): bool
    {
        return McpPermissions::canReadCoupons();
    }

    /**
     * @param mixed $coupons
     * @return array<int, array<string, mixed>>
     */
    public static function projectCoupons($coupons): array
    {
        return McpDataHelper::mapList($coupons, function ($coupon) {
            return self::projectSingleCoupon($coupon);
        });
    }

    /**
     * @param array<string, mixed> $coupon
     * @return array<string, mixed>
     */
    public static function projectSingleCoupon(array $coupon): array
    {
        $discount  = isset($coupon['discount']) ? McpDataHelper::toFloat($coupon['discount']) : 0.0;
        $deduction = isset($coupon['deduction']) ? McpDataHelper::toFloat($coupon['deduction']) : 0.0;
        $startRaw  = isset($coupon['startDate']) ? McpDataHelper::toNullableString($coupon['startDate']) : null;
        $expRaw    = isset($coupon['expirationDate']) ? McpDataHelper::toNullableString($coupon['expirationDate']) : null;

        return array(
            'id'             => isset($coupon['id']) ? McpDataHelper::toInt($coupon['id']) : 0,
            'code'           => isset($coupon['code']) ? McpDataHelper::toString($coupon['code']) : '',
            'couponType'     => self::resolveCouponType($discount, $deduction),
            'discount'       => $discount,
            'deduction'      => $deduction,
            'limit'          => isset($coupon['limit']) ? McpDataHelper::toInt($coupon['limit']) : 0,
            'customerLimit'  => isset($coupon['customerLimit']) ? McpDataHelper::toInt($coupon['customerLimit']) : 0,
            'used'           => isset($coupon['used']) ? McpDataHelper::toInt($coupon['used']) : 0,
            'status'         => isset($coupon['status']) ? McpDataHelper::toString($coupon['status'], 'visible') : 'visible',
            'startDate'      => $startRaw !== null ? substr($startRaw, 0, 10) : null,
            'expirationDate' => $expRaw !== null ? substr($expRaw, 0, 10) : null,
            'allServices'    => isset($coupon['allServices']) ? McpDataHelper::toBool($coupon['allServices']) : false,
            'allEvents'      => isset($coupon['allEvents']) ? McpDataHelper::toBool($coupon['allEvents']) : false,
            'allPackages'    => isset($coupon['allPackages']) ? McpDataHelper::toBool($coupon['allPackages']) : false,
            'serviceIds'     => self::extractEntityIds(isset($coupon['serviceList']) ? $coupon['serviceList'] : array()),
            'eventIds'       => self::extractEntityIds(isset($coupon['eventList']) ? $coupon['eventList'] : array()),
            'packageIds'     => self::extractEntityIds(isset($coupon['packageList']) ? $coupon['packageList'] : array()),
        );
    }

    public static function resolveCouponType(float $discount, float $deduction): string
    {
        if ($discount > 0.0 && $deduction > 0.0) {
            return 'combined';
        }

        if ($deduction > 0.0) {
            return 'fixed';
        }

        return 'percentage';
    }

    /**
     * @param mixed $entities
     * @return array<int, int>
     */
    private static function extractEntityIds($entities): array
    {
        if (!is_array($entities)) {
            return array();
        }

        $ids = array();
        foreach ($entities as $entity) {
            if (is_array($entity) && isset($entity['id'])) {
                $id = McpDataHelper::toInt($entity['id']);
                if ($id > 0) {
                    $ids[] = $id;
                }
            }
        }

        return $ids;
    }
}
