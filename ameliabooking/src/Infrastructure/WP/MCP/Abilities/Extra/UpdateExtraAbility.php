<?php

/**
 * @copyright © Melograno Ventures. All rights reserved.
 * @licence   See LICENCE.md for license details.
 */

declare(strict_types=1);

namespace AmeliaBooking\Infrastructure\WP\MCP\Abilities\Extra;

use AmeliaBooking\Application\Controller\Bookable\Extra\UpdateExtraController;
use AmeliaBooking\Domain\Entity\Bookable\Service\Extra;
use AmeliaBooking\Infrastructure\Common\Exceptions\NotFoundException;
use AmeliaBooking\Infrastructure\WP\MCP\Abilities\AbstractAmeliaAbility;
use AmeliaBooking\Infrastructure\WP\MCP\Support\McpApplicationInvoker;
use AmeliaBooking\Infrastructure\WP\MCP\Support\McpDataHelper;
use AmeliaBooking\Infrastructure\WP\MCP\Support\McpPermissions;
use Throwable;
use WP_Error;

class UpdateExtraAbility extends AbstractAmeliaAbility
{
    public function getName(): string
    {
        return 'amelia/update-extra';
    }

    protected function getLabel(): string
    {
        return __('Update Service Extra', 'ameliabooking');
    }

    protected function getDescription(): string
    {
        return __(
            'Use when the user wants to update an existing service extra (name, price, duration, maxQuantity,'
            . ' description, position, aggregatedPrice, or reassign serviceId).'
            . ' Only pass the fields that should change — omitted fields are preserved automatically.'
            . ' Confirm changes with the user before calling.',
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
                'extraId'         => array(
                    'type'        => 'integer',
                    'minimum'     => 1,
                    'description' => 'Extra ID to update (required). Use amelia/list-extras to find IDs.',
                ),
                'serviceId'       => array(
                    'type'        => 'integer',
                    'minimum'     => 1,
                    'description' => 'Optional updated service ID if moving this extra to another service.',
                ),
                'name'            => array(
                    'type'        => 'string',
                    'description' => 'Updated extra name.',
                ),
                'price'           => array(
                    'type'        => 'number',
                    'minimum'     => 0,
                    'description' => 'Updated extra price (>= 0).',
                ),
                'duration'        => array(
                    'type'        => 'integer',
                    'minimum'     => 0,
                    'description' => 'Updated extra duration in seconds (pass 0 to remove extra duration).',
                ),
                'maxQuantity'     => array(
                    'type'        => 'integer',
                    'minimum'     => 1,
                    'description' => 'Updated maximum quantity selectable per booking (>= 1).',
                ),
                'description'     => array(
                    'type'        => 'string',
                    'description' => 'Updated public description (pass "" to clear).',
                ),
                'aggregatedPrice' => array(
                    'type'        => 'boolean',
                    'description' => 'Whether extra price multiplies by number of persons in group bookings.',
                ),
                'position'        => array(
                    'type'        => 'integer',
                    'minimum'     => 1,
                    'description' => 'Updated 1-based display order position.',
                ),
            ),
            'required'             => array('extraId'),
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
                'extra'         => array(
                    'type'       => 'object',
                    'properties' => array(
                        'id'              => array('type' => 'integer'),
                        'serviceId'       => array('type' => 'integer'),
                        'name'            => array('type' => 'string'),
                        'description'     => array('type' => array('string', 'null')),
                        'price'           => array('type' => 'number'),
                        'maxQuantity'     => array('type' => 'integer'),
                        'duration'        => array('type' => 'integer'),
                        'position'        => array('type' => 'integer'),
                        'aggregatedPrice' => array('type' => 'boolean'),
                    ),
                ),
                'updatedFields' => array(
                    'type'  => 'array',
                    'items' => array('type' => 'string'),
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
        if (!McpPermissions::isExtrasAvailable()) {
            return new WP_Error(
                'amelia_feature_unavailable',
                __('Service extras are not available or enabled in your current Amelia setup.', 'ameliabooking'),
                array('status' => 403)
            );
        }

        $extraId = isset($input['extraId']) ? McpDataHelper::toInt($input['extraId']) : 0;
        if ($extraId <= 0) {
            return new WP_Error(
                'amelia_invalid_extra',
                __('Valid extraId (>0) is required.', 'ameliabooking'),
                array('status' => 400)
            );
        }

        $container = McpApplicationInvoker::getContainer();

        try {
            $existing = $container->get('domain.bookable.extra.repository')->getById($extraId);
            if (!$existing instanceof Extra) {
                throw new NotFoundException('Extra not found');
            }
        } catch (Throwable $e) {
            return new WP_Error(
                'amelia_not_found',
                sprintf(
                    /* translators: %d: extra ID */
                    __('Extra ID %d not found. Use amelia/list-extras to find valid IDs.', 'ameliabooking'),
                    $extraId
                ),
                array('status' => 404)
            );
        }

        if (array_key_exists('serviceId', $input)) {
            $targetServiceId = McpDataHelper::toInt($input['serviceId']);
            if ($targetServiceId <= 0) {
                return new WP_Error(
                    'amelia_invalid_extra',
                    __('serviceId must be a positive integer.', 'ameliabooking'),
                    array('status' => 400)
                );
            }
            try {
                $svc = $container->get('domain.bookable.service.repository')->getById($targetServiceId);
                if (!$svc) {
                    throw new NotFoundException('Service not found');
                }
            } catch (Throwable $e) {
                return new WP_Error(
                    'amelia_not_found',
                    sprintf(
                        /* translators: %d: service ID */
                        __('Service ID %d not found. Use amelia/list-services to find valid IDs.', 'ameliabooking'),
                        $targetServiceId
                    ),
                    array('status' => 404)
                );
            }
        }

        $merged = self::mergeExtraUpdatePayload($existing->toArray(), $input);
        if ($merged instanceof WP_Error) {
            return $merged;
        }

        $data = McpApplicationInvoker::invoke(
            UpdateExtraController::class,
            $merged['payload'],
            array('id' => $extraId)
        );

        if ($data instanceof WP_Error) {
            return $data;
        }

        $data  = is_array($data) ? $data : array();
        $extra = isset($data['extra']) && is_array($data['extra']) ? $data['extra'] : $merged['payload'];
        if (!isset($extra['id'])) {
            $extra['id'] = $extraId;
        }

        return array(
            'extra'         => ListExtrasAbility::projectExtra($extra),
            'updatedFields' => $merged['updatedFields'],
        );
    }

    public function checkPermission(): bool
    {
        return McpPermissions::canWriteExtras();
    }

    /**
     * UpdateExtraCommandHandler requires non-null `name`, `description`, `price`, `maxQuantity`, and `duration`.
     * Normalizing null `description` -> '' and null `duration` -> 0 satisfies `checkMandatoryFields()` while
     * preserving empty VO semantics in `ExtraFactory::create()`.
     *
     * @param array<string, mixed> $existing
     * @param array<string, mixed> $input
     * @return array{payload: array<string, mixed>, updatedFields: array<int, string>}|WP_Error
     */
    public static function mergeExtraUpdatePayload(array $existing, array $input)
    {
        $payload = array(
            'serviceId'       => isset($existing['serviceId']) ? McpDataHelper::toInt($existing['serviceId']) : 0,
            'name'            => isset($existing['name']) ? McpDataHelper::toString($existing['name']) : '',
            'description'     => isset($existing['description'])
                ? McpDataHelper::toString($existing['description'])
                : '',
            'price'           => isset($existing['price']) ? McpDataHelper::toFloat($existing['price']) : 0.0,
            'maxQuantity'     => isset($existing['maxQuantity']) ? max(1, McpDataHelper::toInt($existing['maxQuantity'], 1)) : 1,
            'duration'        => isset($existing['duration'])
                ? max(0, McpDataHelper::toInt($existing['duration']))
                : 0,
            'position'        => isset($existing['position']) ? max(1, McpDataHelper::toInt($existing['position'], 1)) : 1,
            'aggregatedPrice' => array_key_exists('aggregatedPrice', $existing) && $existing['aggregatedPrice'] !== null
                ? McpDataHelper::toBool($existing['aggregatedPrice'], true)
                : true,
            'translations'    => isset($existing['translations']) ? $existing['translations'] : null,
        );

        $updatedFields = array();

        if (array_key_exists('serviceId', $input)) {
            $serviceId = McpDataHelper::toInt($input['serviceId']);
            if ($serviceId <= 0) {
                return new WP_Error(
                    'amelia_invalid_extra',
                    __('serviceId must be a positive integer.', 'ameliabooking'),
                    array('status' => 400)
                );
            }
            $payload['serviceId'] = $serviceId;
            $updatedFields[]      = 'serviceId';
        }

        if (array_key_exists('name', $input)) {
            $name = sanitize_text_field(trim(McpDataHelper::toString($input['name'])));
            if ($name === '') {
                return new WP_Error(
                    'amelia_invalid_extra',
                    __('Extra name cannot be empty.', 'ameliabooking'),
                    array('status' => 400)
                );
            }
            $payload['name'] = $name;
            $updatedFields[] = 'name';
        }

        if (array_key_exists('price', $input)) {
            if (!is_numeric($input['price']) || (float) $input['price'] < 0.0) {
                return new WP_Error(
                    'amelia_invalid_extra',
                    __('price must be a non-negative number.', 'ameliabooking'),
                    array('status' => 400)
                );
            }
            $payload['price'] = (float) $input['price'];
            $updatedFields[]  = 'price';
        }

        if (array_key_exists('duration', $input)) {
            $dur = McpDataHelper::toInt($input['duration'], -1);
            if ($dur < 0) {
                return new WP_Error(
                    'amelia_invalid_extra',
                    __('duration must be 0 or a positive integer in seconds.', 'ameliabooking'),
                    array('status' => 400)
                );
            }
            $payload['duration'] = $dur;
            $updatedFields[]     = 'duration';
        }

        if (array_key_exists('maxQuantity', $input)) {
            $maxQty = McpDataHelper::toInt($input['maxQuantity'], 0);
            if ($maxQty < 1) {
                return new WP_Error(
                    'amelia_invalid_extra',
                    __('maxQuantity must be at least 1.', 'ameliabooking'),
                    array('status' => 400)
                );
            }
            $payload['maxQuantity'] = $maxQty;
            $updatedFields[]        = 'maxQuantity';
        }

        if (array_key_exists('description', $input)) {
            $payload['description'] = sanitize_textarea_field(McpDataHelper::toString($input['description']));
            $updatedFields[]        = 'description';
        }

        if (array_key_exists('aggregatedPrice', $input)) {
            $payload['aggregatedPrice'] = McpDataHelper::toBool($input['aggregatedPrice'], true);
            $updatedFields[]            = 'aggregatedPrice';
        }

        if (array_key_exists('position', $input)) {
            $pos = McpDataHelper::toInt($input['position'], 0);
            if ($pos < 1) {
                return new WP_Error(
                    'amelia_invalid_extra',
                    __('position must be at least 1.', 'ameliabooking'),
                    array('status' => 400)
                );
            }
            $payload['position'] = $pos;
            $updatedFields[]     = 'position';
        }

        if ($updatedFields === array()) {
            return new WP_Error(
                'amelia_empty_update',
                __('Provide at least one extra field to update.', 'ameliabooking'),
                array('status' => 400)
            );
        }

        return array(
            'payload'       => $payload,
            'updatedFields' => $updatedFields,
        );
    }
}
