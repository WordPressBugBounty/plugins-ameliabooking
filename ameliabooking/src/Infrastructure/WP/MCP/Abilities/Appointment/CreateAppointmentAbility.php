<?php

/**
 * @copyright © Melograno Ventures. All rights reserved.
 * @licence   See LICENCE.md for license details.
 */

declare(strict_types=1);

namespace AmeliaBooking\Infrastructure\WP\MCP\Abilities\Appointment;

use AmeliaBooking\Application\Controller\Booking\Appointment\AddAppointmentController;
use AmeliaBooking\Domain\Common\Exceptions\CouponExpiredException;
use AmeliaBooking\Domain\Common\Exceptions\CouponInvalidException;
use AmeliaBooking\Domain\Common\Exceptions\CouponUnknownException;
use AmeliaBooking\Domain\Entity\Coupon\Coupon;
use AmeliaBooking\Domain\Entity\Entities;
use AmeliaBooking\Infrastructure\WP\MCP\Abilities\AbstractAmeliaAbility;
use AmeliaBooking\Infrastructure\WP\MCP\Resources\AppointmentCardAppResource;
use AmeliaBooking\Infrastructure\WP\MCP\Support\McpApplicationInvoker;
use AmeliaBooking\Infrastructure\WP\MCP\Support\McpDataHelper;
use AmeliaBooking\Infrastructure\WP\MCP\Support\McpPermissions;
use WP_Error;

class CreateAppointmentAbility extends AbstractAmeliaAbility
{
    public function getName(): string
    {
        return 'amelia/create-appointment';
    }

    protected function getLabel(): string
    {
        return __('Create Appointment', 'ameliabooking');
    }

    protected function getDescription(): string
    {
        return __(
            'Use when the user wants to book, schedule, or reserve an appointment for a customer.' .
            ' ALWAYS confirm service, employee, customer, and date/time with the user before calling.' .
            ' Supports optional locationId, group persons count, service extras, couponCode, booking status,' .
            ' and notifyParticipants. When status is omitted, the default booking status from Amelia Settings is used.',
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
    protected function getMcpMeta(): array
    {
        return AppointmentCardAppResource::toolMeta();
    }

    /**
     * @return array<string, mixed>
     */
    protected function getInputSchema(): array
    {
        $properties = array(
            'serviceId'    => array(
                'type'        => 'integer',
                'description' => 'Service ID. Use amelia/list-services to find IDs. Confirm with the user before submitting.',
            ),
            'providerId'   => array(
                'type'        => 'integer',
                'description' => 'Provider/employee ID. Use amelia/list-employees to find IDs. Confirm with the user before submitting.',
            ),
            'customerId'   => array(
                'type'        => 'integer',
                'description' => 'Customer ID. Use amelia/list-customers to find IDs. Confirm with the user before submitting.',
            ),
            'bookingStart' => array(
                'type'        => 'string',
                'pattern'     => '^\d{4}-\d{2}-\d{2} \d{2}:\d{2}$',
                'description' => 'Appointment start date and time in YYYY-MM-DD HH:mm format' .
                    ' (e.g. "2025-12-25 14:00"). Confirm with the user before submitting.',
            ),
        );

        // Always declared so a group request on a lower plan reaches execute() and gets the plan message,
        // instead of a schema error about an unknown property.
        $properties['persons'] = array(
            'type'        => 'integer',
            'minimum'     => 1,
            'description' => McpPermissions::isStarterAvailable()
                ? 'Number of persons for group appointments. Default: 1.'
                : 'Number of persons. Only 1 is available on the current Amelia plan; group appointments need a higher plan.',
        );

        if (McpPermissions::isLocationsAvailable()) {
            $properties['locationId'] = array(
                'type'        => 'integer',
                'minimum'     => 1,
                'description' => 'Optional location ID. Use amelia/list-locations to find IDs.',
            );
        }

        if (McpPermissions::isExtrasAvailable()) {
            $properties['extras'] = array(
                'type'        => 'array',
                'description' => 'Optional service extras to include (see extras[] in amelia/list-services).',
                'items'       => array(
                    'type'                 => 'object',
                    'properties'           => array(
                        'id'       => array('type' => 'integer', 'description' => 'Extra ID'),
                        'quantity' => array('type' => 'integer', 'minimum' => 1),
                    ),
                    'required'             => array('id', 'quantity'),
                    'additionalProperties' => false,
                ),
            );
        }

        if (McpPermissions::isCouponsAvailable()) {
            $properties['couponCode'] = array(
                'type'        => 'string',
                'description' => 'Optional promotional coupon code to apply (validated for service and customer).',
            );
        }

        $properties['status']             = array(
            'type'        => 'string',
            'enum'        => array('approved', 'pending'),
            'description' => 'Optional initial booking status ("approved" or "pending").' .
                ' When omitted, inherits defaultAppointmentStatus from Amelia Settings.',
        );
        $properties['notifyParticipants'] = array(
            'type'        => 'boolean',
            'description' => 'Whether to send confirmation notifications to customer and employee. Default: true.',
        );
        $properties['internalNotes'] = array(
            'type'        => 'string',
            'description' => 'Internal notes for the appointment (optional).',
        );
        $properties['language']      = AppointmentCardAppResource::languageSchemaProperty();

        return array(
            'type'                 => 'object',
            'properties'           => $properties,
            'required'             => array('serviceId', 'providerId', 'customerId', 'bookingStart'),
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
                'appointment'           => array(
                    'type'        => array('object', 'null'),
                    'description' => 'The newly created appointment (null when slot is unavailable)',
                    'properties'  => array(
                        'id'            => array('type' => 'integer', 'description' => 'Appointment ID'),
                        'serviceId'     => array('type' => 'integer'),
                        'providerId'    => array('type' => 'integer'),
                        'locationId'    => array('type' => array('integer', 'null')),
                        'bookingStart'  => array('type' => 'string', 'description' => 'YYYY-MM-DD HH:mm:ss'),
                        'bookingEnd'    => array('type' => 'string', 'description' => 'YYYY-MM-DD HH:mm:ss'),
                        'status'        => array(
                            'type'        => 'string',
                            'description' => '"approved", "pending", "canceled", "rejected", "waiting"',
                        ),
                        'internalNotes' => array('type' => array('string', 'null')),
                        'bookings'      => array(
                            'type'  => 'array',
                            'items' => array(
                                'type'       => 'object',
                                'properties' => array(
                                    'id'         => array('type' => 'integer', 'description' => 'CustomerBooking ID'),
                                    'customerId' => array('type' => 'integer'),
                                    'persons'    => array('type' => 'integer'),
                                    'status'     => array('type' => 'string'),
                                    'price'      => array('type' => 'number'),
                                ),
                            ),
                        ),
                    ),
                ),
                'recurring'             => array(
                    'type'        => 'array',
                    'items'       => array('type' => 'object'),
                    'description' => 'Additional appointments created for recurring bookings',
                ),
                'timeSlotUnavailable'   => array('type' => 'boolean', 'description' => 'True when the slot was already taken'),
                'customerAlreadyBooked' => array(
                    'type'        => 'boolean',
                    'description' => 'True when the customer has an existing booking for this slot',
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
        $serviceId    = isset($input['serviceId']) ? McpDataHelper::toInt($input['serviceId']) : 0;
        $providerId   = isset($input['providerId']) ? McpDataHelper::toInt($input['providerId']) : 0;
        $customerId   = isset($input['customerId']) ? McpDataHelper::toInt($input['customerId']) : 0;
        $bookingStart = isset($input['bookingStart'])
            ? sanitize_text_field(McpDataHelper::toString($input['bookingStart']))
            : '';

        if (
            $serviceId <= 0
            || $providerId <= 0
            || $customerId <= 0
            || McpDataHelper::parseDateTime($bookingStart, 'Y-m-d H:i', wp_timezone()) === null
        ) {
            return new WP_Error(
                'amelia_invalid_appointment',
                __('Valid serviceId, providerId, customerId, and bookingStart (YYYY-MM-DD HH:mm) are required.', 'ameliabooking'),
                array('status' => 400)
            );
        }

        if (isset($input['persons']) && McpDataHelper::toInt($input['persons'], 1) > 1 && !McpPermissions::isStarterAvailable()) {
            return new WP_Error(
                'amelia_feature_unavailable',
                __('Group appointments for multiple persons are not available in your current Amelia plan.', 'ameliabooking'),
                array('status' => 403)
            );
        }

        if (isset($input['locationId']) && McpDataHelper::toNullableId($input['locationId']) !== null && !McpPermissions::isLocationsAvailable()) {
            return new WP_Error(
                'amelia_feature_unavailable',
                __('Locations are not available in your current Amelia plan.', 'ameliabooking'),
                array('status' => 403)
            );
        }

        if (!empty($input['extras']) && !McpPermissions::isExtrasAvailable()) {
            return new WP_Error(
                'amelia_feature_unavailable',
                __('Service extras are not available or enabled in your current Amelia setup.', 'ameliabooking'),
                array('status' => 403)
            );
        }

        $extras = self::normalizeExtras(isset($input['extras']) ? $input['extras'] : array());
        if ($extras instanceof WP_Error) {
            return $extras;
        }

        $couponId = null;
        $rawCode  = isset($input['couponCode']) ? sanitize_text_field(McpDataHelper::toString($input['couponCode'])) : '';
        if ($rawCode !== '') {
            if (!McpPermissions::isCouponsAvailable()) {
                return new WP_Error(
                    'amelia_feature_unavailable',
                    __('Coupons are not available or enabled in your current Amelia setup.', 'ameliabooking'),
                    array('status' => 403)
                );
            }
            $resolvedCoupon = self::resolveCouponCode($rawCode, $serviceId, $customerId);
            if ($resolvedCoupon instanceof WP_Error) {
                return $resolvedCoupon;
            }
            $couponId = $resolvedCoupon;
        }

        $persons            = isset($input['persons']) ? max(1, McpDataHelper::toInt($input['persons'], 1)) : 1;
        $locationId         = isset($input['locationId']) ? McpDataHelper::toNullableId($input['locationId']) : null;
        $notifyParticipants = isset($input['notifyParticipants']) ? (McpDataHelper::toBool($input['notifyParticipants'], true) ? 1 : 0) : 1;
        $notes              = isset($input['internalNotes'])
            ? sanitize_textarea_field(McpDataHelper::toString($input['internalNotes']))
            : '';

        $bookingItem = array(
            'customerId' => $customerId,
            'persons'    => $persons,
        );

        $rawStatus = isset($input['status']) ? McpDataHelper::toString($input['status']) : '';
        if (in_array($rawStatus, array('approved', 'pending'), true)) {
            $bookingItem['status'] = $rawStatus;
        }

        if ($extras !== array()) {
            $bookingItem['extras'] = $extras;
        }

        if ($couponId !== null) {
            $bookingItem['couponId'] = $couponId;
        }

        $data = McpApplicationInvoker::invoke(
            AddAppointmentController::class,
            array(
                'serviceId'          => $serviceId,
                'providerId'         => $providerId,
                'bookingStart'       => $bookingStart,
                'notifyParticipants' => $notifyParticipants,
                'internalNotes'      => $notes,
                'locationId'         => $locationId,
                'recurring'          => array(),
                'bookings'           => array($bookingItem),
            )
        );

        if ($data instanceof WP_Error) {
            return $data;
        }

        return self::projectAppointmentResult(is_array($data) ? $data : array());
    }

    public function checkPermission(): bool
    {
        return McpPermissions::canWriteAppointments();
    }

    /**
     * @param mixed $rawExtras
     * @return array<int, array{extraId: int, quantity: int}>|WP_Error
     */
    public static function normalizeExtras($rawExtras)
    {
        if ($rawExtras === array() || $rawExtras === null) {
            return array();
        }

        if (!is_array($rawExtras)) {
            return new WP_Error(
                'amelia_invalid_appointment',
                __('extras must be an array of { id, quantity } objects.', 'ameliabooking'),
                array('status' => 400)
            );
        }

        $normalized = array();
        foreach ($rawExtras as $extra) {
            if (!is_array($extra)) {
                return new WP_Error(
                    'amelia_invalid_appointment',
                    __('Each extra item must be an object containing id and quantity.', 'ameliabooking'),
                    array('status' => 400)
                );
            }

            $extraId  = isset($extra['id'])
                ? McpDataHelper::toInt($extra['id'])
                : (isset($extra['extraId']) ? McpDataHelper::toInt($extra['extraId']) : 0);
            $quantity = isset($extra['quantity']) ? McpDataHelper::toInt($extra['quantity']) : 0;

            if ($extraId <= 0 || $quantity <= 0) {
                return new WP_Error(
                    'amelia_invalid_appointment',
                    __('Each extra requires a positive id and positive quantity.', 'ameliabooking'),
                    array('status' => 400)
                );
            }

            $normalized[] = array(
                'extraId'  => $extraId,
                'quantity' => $quantity,
            );
        }

        return $normalized;
    }

    /**
     * @return int|WP_Error
     */
    private static function resolveCouponCode(string $code, int $serviceId, int $customerId)
    {
        try {
            $coupon = McpApplicationInvoker::getContainer()
                ->get('application.coupon.service')
                ->processCoupon($code, array($serviceId), Entities::APPOINTMENT, $customerId, true);

            $couponArray = $coupon instanceof Coupon ? $coupon->toArray() : array();
            $couponId    = isset($couponArray['id']) ? McpDataHelper::toInt($couponArray['id']) : 0;

            if ($couponId <= 0) {
                return new WP_Error(
                    'amelia_invalid_coupon',
                    sprintf(
                        /* translators: %s: coupon code */
                        __('Coupon "%s" could not be applied to this service.', 'ameliabooking'),
                        $code
                    ),
                    array('status' => 400)
                );
            }

            return $couponId;
        } catch (CouponUnknownException | CouponInvalidException | CouponExpiredException $e) {
            return new WP_Error(
                'amelia_invalid_coupon',
                $e->getMessage(),
                array('status' => 400)
            );
        }
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public static function projectAppointmentResult(array $data): array
    {
        $appointment = null;
        if (isset($data['appointment']) && is_array($data['appointment'])) {
            $raw         = $data['appointment'];
            $appointment = array(
                'id'            => isset($raw['id']) ? McpDataHelper::toInt($raw['id']) : 0,
                'serviceId'     => isset($raw['serviceId']) ? McpDataHelper::toInt($raw['serviceId']) : 0,
                'providerId'    => isset($raw['providerId']) ? McpDataHelper::toInt($raw['providerId']) : 0,
                'locationId'    => isset($raw['locationId']) ? McpDataHelper::toNullableId($raw['locationId']) : null,
                'bookingStart'  => isset($raw['bookingStart']) ? McpDataHelper::toString($raw['bookingStart']) : '',
                'bookingEnd'    => isset($raw['bookingEnd']) ? McpDataHelper::toString($raw['bookingEnd']) : '',
                'status'        => isset($raw['status']) ? McpDataHelper::toString($raw['status']) : '',
                'internalNotes' => isset($raw['internalNotes']) ? McpDataHelper::toNullableString($raw['internalNotes']) : null,
                'bookings'      => McpDataHelper::mapList(
                    isset($raw['bookings']) ? $raw['bookings'] : array(),
                    function ($booking) {
                        return array(
                            'id'         => isset($booking['id']) ? McpDataHelper::toInt($booking['id']) : 0,
                            'customerId' => isset($booking['customerId']) ? McpDataHelper::toInt($booking['customerId']) : 0,
                            'persons'    => isset($booking['persons']) ? McpDataHelper::toInt($booking['persons'], 1) : 1,
                            'status'     => isset($booking['status']) ? McpDataHelper::toString($booking['status']) : '',
                            'price'      => isset($booking['price']) ? McpDataHelper::toFloat($booking['price']) : 0.0,
                        );
                    }
                ),
            );
        }

        return array(
            'appointment'           => $appointment,
            'recurring'             => isset($data['recurring']) && is_array($data['recurring'])
                ? array_values($data['recurring'])
                : array(),
            'timeSlotUnavailable'   => isset($data['timeSlotUnavailable'])
                ? McpDataHelper::toBool($data['timeSlotUnavailable'])
                : false,
            'customerAlreadyBooked' => isset($data['customerAlreadyBooked'])
                ? McpDataHelper::toBool($data['customerAlreadyBooked'])
                : false,
        );
    }
}
