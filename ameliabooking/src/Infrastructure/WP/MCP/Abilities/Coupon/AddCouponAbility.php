<?php

/**
 * @copyright © Melograno Ventures. All rights reserved.
 * @licence   See LICENCE.md for license details.
 */

declare(strict_types=1);

namespace AmeliaBooking\Infrastructure\WP\MCP\Abilities\Coupon;

use AmeliaBooking\Application\Controller\Coupon\AddCouponController;
use AmeliaBooking\Domain\Collection\AbstractCollection;
use AmeliaBooking\Infrastructure\WP\MCP\Abilities\AbstractAmeliaAbility;
use AmeliaBooking\Infrastructure\WP\MCP\Support\McpApplicationInvoker;
use AmeliaBooking\Infrastructure\WP\MCP\Support\McpDataHelper;
use AmeliaBooking\Infrastructure\WP\MCP\Support\McpPermissions;
use WP_Error;

class AddCouponAbility extends AbstractAmeliaAbility
{
    public function getName(): string
    {
        return 'amelia/add-coupon';
    }

    protected function getLabel(): string
    {
        return __('Add Coupon', 'ameliabooking');
    }

    protected function getDescription(): string
    {
        return __(
            'Use when the user wants to create or set up a new promotional discount coupon.' .
            ' ALWAYS confirm the coupon code and discount value (percentage discount or fixed deduction) with the user before calling.' .
            ' Smart defaults when omitted: unlimited usage (limit=0, customerLimit=0), status="visible", and if no service/event/package' .
            ' scope is specified, the coupon automatically applies to all services, events, and packages.',
            'ameliabooking'
        );
    }

    protected function getCategory(): string
    {
        return self::CATEGORY_WRITE;
    }

    /**
     * @return array<string, mixed>
     */
    protected function getInputSchema(): array
    {
        return array(
            'type'                 => 'object',
            'properties'           => array(
                'code'           => array(
                    'type'        => 'string',
                    'description' => 'Coupon promo code (required, e.g. "SUMMER20"). Confirm with the user before submitting.',
                ),
                'discount'       => array(
                    'type'        => 'number',
                    'minimum'     => 0,
                    'maximum'     => 100,
                    'description' => 'Percentage discount from 0 to 100 (e.g. 20 for 20% off). Provide discount and/or deduction > 0.',
                ),
                'deduction'      => array(
                    'type'        => 'number',
                    'minimum'     => 0,
                    'description' => 'Fixed monetary discount amount (e.g. 15 for 15 currency units off). Provide discount and/or deduction > 0.',
                ),
                'limit'          => array(
                    'type'        => 'integer',
                    'minimum'     => 0,
                    'description' => 'Maximum total uses across all customers (0 = unlimited). Default: 0.',
                ),
                'customerLimit'  => array(
                    'type'        => 'integer',
                    'minimum'     => 0,
                    'description' => 'Maximum uses per individual customer (0 = unlimited). Default: 0.',
                ),
                'startDate'      => array(
                    'type'        => 'string',
                    'description' => 'Optional start date in YYYY-MM-DD format.',
                ),
                'expirationDate' => array(
                    'type'        => 'string',
                    'description' => 'Optional expiration date in YYYY-MM-DD format.',
                ),
                'status'         => array(
                    'type'        => 'string',
                    'enum'        => array('visible', 'hidden'),
                    'description' => 'Coupon status: "visible" (active) or "hidden" (inactive). Default: "visible".',
                ),
                'allServices'    => array(
                    'type'        => 'boolean',
                    'description' => 'Apply coupon to all services. Defaults to true when no specific scope is provided.',
                ),
                'allEvents'      => array(
                    'type'        => 'boolean',
                    'description' => 'Apply coupon to all events. Defaults to true when no specific scope is provided.',
                ),
                'allPackages'    => array(
                    'type'        => 'boolean',
                    'description' => 'Apply coupon to all packages. Defaults to true when no specific scope is provided.',
                ),
                'services'       => array(
                    'type'        => 'array',
                    'items'       => array('type' => 'integer'),
                    'description' => 'Specific service IDs this coupon applies to (use amelia/list-services to find IDs).',
                ),
                'events'         => array(
                    'type'        => 'array',
                    'items'       => array('type' => 'integer'),
                    'description' => 'Specific event IDs this coupon applies to (use amelia/list-events to find IDs).',
                ),
                'packages'       => array(
                    'type'        => 'array',
                    'items'       => array('type' => 'integer'),
                    'description' => 'Specific package IDs this coupon applies to.',
                ),
            ),
            'required'             => array('code'),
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
                'coupon'          => array(
                    'type'        => 'object',
                    'description' => 'The newly created coupon',
                    'properties'  => array(
                        'id'             => array('type' => 'integer', 'description' => 'Assigned coupon ID'),
                        'code'           => array('type' => 'string'),
                        'couponType'     => array(
                            'type' => 'string',
                            'enum' => array('percentage', 'fixed', 'combined'),
                        ),
                        'discount'       => array('type' => 'number'),
                        'deduction'      => array('type' => 'number'),
                        'limit'          => array('type' => 'integer'),
                        'customerLimit'  => array('type' => 'integer'),
                        'used'           => array('type' => 'integer'),
                        'status'         => array('type' => 'string'),
                        'startDate'      => array('type' => array('string', 'null')),
                        'expirationDate' => array('type' => array('string', 'null')),
                        'allServices'    => array('type' => 'boolean'),
                        'allEvents'      => array('type' => 'boolean'),
                        'allPackages'    => array('type' => 'boolean'),
                        'serviceIds'     => array('type' => 'array', 'items' => array('type' => 'integer')),
                        'eventIds'       => array('type' => 'array', 'items' => array('type' => 'integer')),
                        'packageIds'     => array('type' => 'array', 'items' => array('type' => 'integer')),
                    ),
                ),
                'appliedDefaults' => array(
                    'type'       => 'object',
                    'properties' => array(
                        'scopeDefaultedToAll' => array(
                            'type'        => 'boolean',
                            'description' => 'True when allServices/allEvents/allPackages were enabled automatically',
                        ),
                        'unlimitedTotalUses'  => array('type' => 'boolean'),
                    ),
                ),
            ),
        );
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>|WP_Error
     */
    public function execute(array $input)
    {
        $payload = self::buildCouponPayload($input);
        if ($payload instanceof WP_Error) {
            return $payload;
        }

        $body                = $payload['body'];
        $scopeDefaultedToAll = $payload['scopeDefaultedToAll'];

        $duplicateError = self::checkDuplicateCode($body['code']);
        if ($duplicateError instanceof WP_Error) {
            return $duplicateError;
        }

        $data = McpApplicationInvoker::invoke(AddCouponController::class, $body);
        if ($data instanceof WP_Error) {
            return $data;
        }

        $data   = is_array($data) ? $data : array();
        $coupon = isset($data['coupon']) && is_array($data['coupon']) ? $data['coupon'] : array();

        return array(
            'coupon'          => ListCouponsAbility::projectSingleCoupon($coupon),
            'appliedDefaults' => array(
                'scopeDefaultedToAll' => $scopeDefaultedToAll,
                'unlimitedTotalUses'  => $body['limit'] === 0,
            ),
        );
    }

    public function checkPermission(): bool
    {
        return McpPermissions::canWriteCoupons();
    }

    /**
     * Validate and normalize MCP coupon input into the AddCouponController payload.
     *
     * @param array<string, mixed> $input
     * @return array{body: array<string, mixed>, scopeDefaultedToAll: bool}|WP_Error
     */
    public static function buildCouponPayload(array $input)
    {
        $code = isset($input['code']) ? sanitize_text_field(McpDataHelper::toString($input['code'])) : '';
        if ($code === '') {
            return new WP_Error(
                'amelia_invalid_coupon',
                __('Coupon code cannot be empty.', 'ameliabooking'),
                array('status' => 400)
            );
        }

        if (isset($input['discount']) && !is_numeric($input['discount'])) {
            return new WP_Error(
                'amelia_invalid_coupon',
                __('discount must be a valid number between 0 and 100.', 'ameliabooking'),
                array('status' => 400)
            );
        }

        if (isset($input['deduction']) && !is_numeric($input['deduction'])) {
            return new WP_Error(
                'amelia_invalid_coupon',
                __('deduction must be a valid non-negative number.', 'ameliabooking'),
                array('status' => 400)
            );
        }

        $discount  = isset($input['discount']) ? McpDataHelper::toFloat($input['discount']) : 0.0;
        $deduction = isset($input['deduction']) ? McpDataHelper::toFloat($input['deduction']) : 0.0;

        if ($discount < 0.0 || $discount > 100.0 || $deduction < 0.0 || ($discount <= 0.0 && $deduction <= 0.0)) {
            return new WP_Error(
                'amelia_invalid_coupon',
                __('Specify a positive discount percentage (0–100) and/or a positive fixed deduction amount.', 'ameliabooking'),
                array('status' => 400)
            );
        }

        $tz             = wp_timezone();
        $startDate      = null;
        $expirationDate = null;

        $rawStart = isset($input['startDate']) ? sanitize_text_field(McpDataHelper::toString($input['startDate'])) : '';
        if ($rawStart !== '') {
            if (McpDataHelper::parseDateTime($rawStart, 'Y-m-d', $tz) === null) {
                return new WP_Error(
                    'amelia_invalid_coupon',
                    __('Invalid startDate. Expected valid date in YYYY-MM-DD format.', 'ameliabooking'),
                    array('status' => 400)
                );
            }
            $startDate = $rawStart;
        }

        $rawEnd = isset($input['expirationDate']) ? sanitize_text_field(McpDataHelper::toString($input['expirationDate'])) : '';
        if ($rawEnd !== '') {
            if (McpDataHelper::parseDateTime($rawEnd, 'Y-m-d', $tz) === null) {
                return new WP_Error(
                    'amelia_invalid_coupon',
                    __('Invalid expirationDate. Expected valid date in YYYY-MM-DD format.', 'ameliabooking'),
                    array('status' => 400)
                );
            }
            $expirationDate = $rawEnd;
        }

        if ($startDate !== null && $expirationDate !== null && $startDate > $expirationDate) {
            return new WP_Error(
                'amelia_invalid_coupon',
                __('startDate cannot be later than expirationDate.', 'ameliabooking'),
                array('status' => 400)
            );
        }

        $scopeErrors = array();
        foreach (array('services', 'events', 'packages') as $scopeKey) {
            if (array_key_exists($scopeKey, $input) && is_array($input[$scopeKey])) {
                foreach ($input[$scopeKey] as $rawScopeId) {
                    if (!is_numeric($rawScopeId) || (int) $rawScopeId <= 0) {
                        $scopeErrors[] = $scopeKey;
                        break;
                    }
                }
            }
        }
        if ($scopeErrors !== array()) {
            return new WP_Error(
                'amelia_invalid_coupon',
                sprintf(
                    /* translators: %s: comma-separated list of scope field names */
                    __('Invalid IDs in coupon scope (%s). Every ID must be a positive integer.', 'ameliabooking'),
                    implode(', ', $scopeErrors)
                ),
                array('status' => 400)
            );
        }

        $services = isset($input['services']) ? McpDataHelper::toPositiveIntList($input['services']) : array();
        $events   = isset($input['events']) ? McpDataHelper::toPositiveIntList($input['events']) : array();
        $packages = isset($input['packages']) ? McpDataHelper::toPositiveIntList($input['packages']) : array();

        $hasExplicitScope = array_key_exists('allServices', $input)
            || array_key_exists('allEvents', $input)
            || array_key_exists('allPackages', $input)
            || array_key_exists('services', $input)
            || array_key_exists('events', $input)
            || array_key_exists('packages', $input);

        if (!$hasExplicitScope) {
            $allServices         = true;
            $allEvents           = true;
            $allPackages         = true;
            $scopeDefaultedToAll = true;
        } else {
            $allServices         = isset($input['allServices']) ? McpDataHelper::toBool($input['allServices']) : false;
            $allEvents           = isset($input['allEvents']) ? McpDataHelper::toBool($input['allEvents']) : false;
            $allPackages         = isset($input['allPackages']) ? McpDataHelper::toBool($input['allPackages']) : false;
            $scopeDefaultedToAll = false;

            if (!$allServices && !$allEvents && !$allPackages && $services === array() && $events === array() && $packages === array()) {
                return new WP_Error(
                    'amelia_invalid_coupon',
                    __('Coupon must apply to at least one service, event, or package (or omit scope to apply to all).', 'ameliabooking'),
                    array('status' => 400)
                );
            }
        }

        $rawStatus = isset($input['status']) ? McpDataHelper::toString($input['status']) : '';
        $status    = in_array($rawStatus, array('visible', 'hidden'), true) ? $rawStatus : 'visible';

        return array(
            'body'                => array(
                'code'                  => $code,
                'discount'              => $discount,
                'deduction'             => $deduction,
                'limit'                 => isset($input['limit']) ? max(0, McpDataHelper::toInt($input['limit'])) : 0,
                'customerLimit'         => isset($input['customerLimit']) ? max(0, McpDataHelper::toInt($input['customerLimit'])) : 0,
                'status'                => $status,
                'startDate'             => $startDate ?? '',
                'expirationDate'        => $expirationDate ?? '',
                'notificationInterval'  => 0,
                'notificationRecurring' => false,
                'allServices'           => $allServices,
                'allEvents'             => $allEvents,
                'allPackages'           => $allPackages,
                'services'              => $allServices ? array() : $services,
                'events'                => $allEvents ? array() : $events,
                'packages'              => $allPackages ? array() : $packages,
            ),
            'scopeDefaultedToAll' => $scopeDefaultedToAll,
        );
    }

    private static function checkDuplicateCode(string $code): ?WP_Error
    {
        $container       = McpApplicationInvoker::getContainer();
        $caseInsensitive = (bool) $container->getSettingsService()->getSetting('payments', 'couponsCaseInsensitive');
        $existing        = $container->get('domain.coupon.repository')->getAllByCriteria(array(
            'code'                   => $code,
            'couponsCaseInsensitive' => $caseInsensitive,
        ));

        if ($existing instanceof AbstractCollection && $existing->length() > 0) {
            return new WP_Error(
                'amelia_duplicate_coupon',
                sprintf(
                    /* translators: %s: coupon code */
                    __('A coupon with code "%s" already exists. Use amelia/list-coupons to inspect it.', 'ameliabooking'),
                    $code
                ),
                array('status' => 409)
            );
        }

        return null;
    }
}
