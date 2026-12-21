<?php

/**
 * @copyright © Melograno Ventures. All rights reserved.
 * @licence   See LICENCE.md for license details.
 */

declare(strict_types=1);

namespace AmeliaBooking\Infrastructure\WP\MCP\Abilities\Extra;

use AmeliaBooking\Application\Controller\Bookable\Extra\AddExtraController;
use AmeliaBooking\Domain\Collection\AbstractCollection;
use AmeliaBooking\Infrastructure\Common\Exceptions\NotFoundException;
use AmeliaBooking\Infrastructure\WP\MCP\Abilities\AbstractAmeliaAbility;
use AmeliaBooking\Infrastructure\WP\MCP\Support\McpApplicationInvoker;
use AmeliaBooking\Infrastructure\WP\MCP\Support\McpDataHelper;
use AmeliaBooking\Infrastructure\WP\MCP\Support\McpPermissions;
use Throwable;
use WP_Error;

class AddExtraAbility extends AbstractAmeliaAbility
{
    public function getName(): string
    {
        return 'amelia/add-extra';
    }

    protected function getLabel(): string
    {
        return __('Add Service Extra', 'ameliabooking');
    }

    protected function getDescription(): string
    {
        return __(
            'Use when the user wants to add a new optional add-on / extra to an existing service'
            . ' (e.g. "Hot Stones", "Hair Wash", "Extended Session").'
            . ' Confirm serviceId, extra name, and price with the user before calling.',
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
                'serviceId'       => array(
                    'type'        => 'integer',
                    'minimum'     => 1,
                    'description' => 'Service ID this extra belongs to (required). Use amelia/list-services to find IDs.',
                ),
                'name'            => array(
                    'type'        => 'string',
                    'description' => 'Extra name (required). Confirm with the user before calling.',
                ),
                'price'           => array(
                    'type'        => 'number',
                    'minimum'     => 0,
                    'description' => 'Extra price (>= 0, required).',
                ),
                'duration'        => array(
                    'type'        => 'integer',
                    'minimum'     => 0,
                    'description' => 'Optional extra duration in seconds added to the appointment (e.g. 900 for 15 min, 0 for no extra time). Default: 0.',
                ),
                'maxQuantity'     => array(
                    'type'        => 'integer',
                    'minimum'     => 1,
                    'description' => 'Maximum quantity a customer can select per booking. Default: 1.',
                ),
                'description'     => array(
                    'type'        => 'string',
                    'description' => 'Optional public description shown on booking forms.',
                ),
                'aggregatedPrice' => array(
                    'type'        => 'boolean',
                    'description' => 'Whether extra price multiplies by number of persons in group bookings. Default: true.',
                ),
                'position'        => array(
                    'type'        => 'integer',
                    'minimum'     => 1,
                    'description' => 'Optional 1-based display order position (auto-assigned at the end when omitted).',
                ),
            ),
            'required'             => array('serviceId', 'name', 'price'),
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
                'extra' => array(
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

        $serviceId = isset($input['serviceId']) ? McpDataHelper::toInt($input['serviceId']) : 0;
        $name      = isset($input['name']) ? sanitize_text_field(trim(McpDataHelper::toString($input['name']))) : '';
        $price     = isset($input['price']) && is_numeric($input['price']) ? (float) $input['price'] : -1.0;

        if ($serviceId <= 0 || $name === '' || $price < 0.0) {
            return new WP_Error(
                'amelia_invalid_extra',
                __('Valid serviceId (>0), non-empty name, and price (>=0) are required.', 'ameliabooking'),
                array('status' => 400)
            );
        }

        $duration    = isset($input['duration']) ? McpDataHelper::toInt($input['duration'], -1) : 0;
        $maxQuantity = isset($input['maxQuantity']) ? McpDataHelper::toInt($input['maxQuantity'], 0) : 1;
        if ($duration < 0 || $maxQuantity < 1) {
            return new WP_Error(
                'amelia_invalid_extra',
                __('duration must be >= 0 and maxQuantity must be >= 1.', 'ameliabooking'),
                array('status' => 400)
            );
        }

        $container = McpApplicationInvoker::getContainer();

        try {
            $service = $container->get('domain.bookable.service.repository')->getById($serviceId);
            if (!$service) {
                throw new NotFoundException('Service not found');
            }
        } catch (Throwable $e) {
            return new WP_Error(
                'amelia_not_found',
                sprintf(
                    /* translators: %d: service ID */
                    __('Service ID %d not found. Use amelia/list-services to find valid IDs.', 'ameliabooking'),
                    $serviceId
                ),
                array('status' => 404)
            );
        }

        $position = isset($input['position']) && McpDataHelper::toInt($input['position']) > 0
            ? McpDataHelper::toInt($input['position'])
            : self::resolveNextPosition($serviceId);
        $desc     = isset($input['description']) ? sanitize_textarea_field(McpDataHelper::toString($input['description'])) : '';
        $aggPrice = isset($input['aggregatedPrice']) ? McpDataHelper::toBool($input['aggregatedPrice'], true) : true;

        $body = array(
            'serviceId'       => $serviceId,
            'name'            => $name,
            'price'           => $price,
            'duration'        => $duration > 0 ? $duration : null,
            'maxQuantity'     => $maxQuantity,
            'description'     => $desc,
            'position'        => $position,
            'aggregatedPrice' => $aggPrice,
        );

        $data = McpApplicationInvoker::invoke(AddExtraController::class, $body);
        if ($data instanceof WP_Error) {
            return $data;
        }

        $data  = is_array($data) ? $data : array();
        $extra = isset($data['extra']) && is_array($data['extra']) ? $data['extra'] : $body;

        return array(
            'extra' => ListExtrasAbility::projectExtra($extra),
        );
    }

    public function checkPermission(): bool
    {
        return McpPermissions::canWriteExtras();
    }

    private static function resolveNextPosition(int $serviceId): int
    {
        try {
            $extras = McpApplicationInvoker::getContainer()
                ->get('domain.bookable.extra.repository')
                ->getAll();

            if (!$extras instanceof AbstractCollection) {
                return 1;
            }

            $maxPosition = 0;
            foreach ($extras->toArray() as $extra) {
                if (
                    is_array($extra)
                    && isset($extra['serviceId'])
                    && (int) $extra['serviceId'] === $serviceId
                    && isset($extra['position'])
                ) {
                    $maxPosition = max($maxPosition, (int) $extra['position']);
                }
            }

            return $maxPosition + 1;
        } catch (Throwable $e) {
            return 1;
        }
    }
}
