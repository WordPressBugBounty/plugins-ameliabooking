<?php

/**
 * @copyright © Melograno Ventures. All rights reserved.
 * @licence   See LICENCE.md for license details.
 */

declare(strict_types=1);

namespace AmeliaBooking\Infrastructure\WP\MCP\Abilities\Location;

use AmeliaBooking\Application\Controller\Location\UpdateLocationController;
use AmeliaBooking\Domain\Entity\Location\Location;
use AmeliaBooking\Infrastructure\Common\Exceptions\NotFoundException;
use AmeliaBooking\Infrastructure\WP\MCP\Abilities\AbstractAmeliaAbility;
use AmeliaBooking\Infrastructure\WP\MCP\Support\McpApplicationInvoker;
use AmeliaBooking\Infrastructure\WP\MCP\Support\McpDataHelper;
use AmeliaBooking\Infrastructure\WP\MCP\Support\McpPermissions;
use Throwable;
use WP_Error;

class UpdateLocationAbility extends AbstractAmeliaAbility
{
    public function getName(): string
    {
        return 'amelia/update-location';
    }

    protected function getLabel(): string
    {
        return __('Update Location', 'ameliabooking');
    }

    protected function getDescription(): string
    {
        return __(
            'Use when the user wants to update an existing business location (name, address, phone, description,'
            . ' coordinates, or visibility). Only pass the fields that should change — existing fields and coordinates'
            . ' are preserved automatically. Confirm changes with the user before calling.',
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
                'locationId'  => array(
                    'type'        => 'integer',
                    'minimum'     => 1,
                    'description' => 'Location ID to update (required). Use amelia/list-locations to find IDs.',
                ),
                'name'        => array(
                    'type'        => 'string',
                    'description' => 'Updated location name.',
                ),
                'address'     => array(
                    'type'        => 'string',
                    'description' => 'Updated street address and city.',
                ),
                'phone'       => array(
                    'type'        => 'string',
                    'description' => 'Updated contact phone number (pass "" to clear).',
                ),
                'description' => array(
                    'type'        => 'string',
                    'description' => 'Updated location description or directions (pass "" to clear).',
                ),
                'latitude'    => array(
                    'type'        => 'number',
                    'minimum'     => -90,
                    'maximum'     => 90,
                    'description' => 'Updated map latitude (-90 to 90, non-zero).',
                ),
                'longitude'   => array(
                    'type'        => 'number',
                    'minimum'     => -180,
                    'maximum'     => 180,
                    'description' => 'Updated map longitude (-180 to 180, non-zero).',
                ),
                'status'      => array(
                    'type'        => 'string',
                    'enum'        => array('visible', 'hidden'),
                    'description' => 'Updated location visibility ("visible" or "hidden").',
                ),
                'pin'         => array(
                    'type'        => 'string',
                    'description' => 'Updated custom map pin icon URL (pass "" to clear).',
                ),
            ),
            'required'             => array('locationId'),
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
                'location'      => array(
                    'type'       => 'object',
                    'properties' => array(
                        'id'          => array('type' => 'integer'),
                        'name'        => array('type' => 'string'),
                        'status'      => array('type' => 'string'),
                        'address'     => array('type' => 'string'),
                        'phone'       => array('type' => array('string', 'null')),
                        'description' => array('type' => array('string', 'null')),
                        'latitude'    => array('type' => 'number'),
                        'longitude'   => array('type' => 'number'),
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
        if (!McpPermissions::isLocationsAvailable()) {
            return new WP_Error(
                'amelia_feature_unavailable',
                __('Locations are not available in your current Amelia plan.', 'ameliabooking'),
                array('status' => 403)
            );
        }

        $locationId = isset($input['locationId']) ? McpDataHelper::toInt($input['locationId']) : 0;
        if ($locationId <= 0) {
            return new WP_Error(
                'amelia_invalid_location',
                __('Valid locationId (>0) is required.', 'ameliabooking'),
                array('status' => 400)
            );
        }

        $container = McpApplicationInvoker::getContainer();

        try {
            $existing = $container->get('domain.locations.repository')->getById($locationId);
            if (!$existing instanceof Location) {
                throw new NotFoundException('Location not found');
            }
        } catch (Throwable $e) {
            return new WP_Error(
                'amelia_not_found',
                sprintf(
                    /* translators: %d: location ID */
                    __('Location ID %d not found. Use amelia/list-locations to find valid IDs.', 'ameliabooking'),
                    $locationId
                ),
                array('status' => 404)
            );
        }

        $merged = self::mergeLocationUpdatePayload($existing->toArray(), $input);
        if ($merged instanceof WP_Error) {
            return $merged;
        }

        $data = McpApplicationInvoker::invoke(
            UpdateLocationController::class,
            $merged['payload'],
            array('id' => $locationId)
        );

        if ($data instanceof WP_Error) {
            return $data;
        }

        $data     = is_array($data) ? $data : array();
        $location = isset($data['location']) && is_array($data['location'])
            ? $data['location']
            : $merged['payload'];

        return array(
            'location'      => array(
                'id'          => isset($location['id']) ? McpDataHelper::toInt($location['id'], $locationId) : $locationId,
                'name'        => isset($location['name']) ? McpDataHelper::toString($location['name']) : '',
                'status'      => isset($location['status']) ? McpDataHelper::toString($location['status'], 'visible') : 'visible',
                'address'     => isset($location['address']) ? McpDataHelper::toString($location['address']) : '',
                'phone'       => !empty($location['phone']) ? McpDataHelper::toString($location['phone']) : null,
                'description' => !empty($location['description']) ? McpDataHelper::toString($location['description']) : null,
                'latitude'    => isset($location['latitude'])
                    ? McpDataHelper::toFloat($location['latitude'], AddLocationAbility::DEFAULT_LATITUDE)
                    : AddLocationAbility::DEFAULT_LATITUDE,
                'longitude'   => isset($location['longitude'])
                    ? McpDataHelper::toFloat($location['longitude'], AddLocationAbility::DEFAULT_LONGITUDE)
                    : AddLocationAbility::DEFAULT_LONGITUDE,
            ),
            'updatedFields' => $merged['updatedFields'],
        );
    }

    public function checkPermission(): bool
    {
        return McpPermissions::canWriteLocations();
    }

    /**
     * @param array<string, mixed> $existing
     * @param array<string, mixed> $input
     * @return array{payload: array<string, mixed>, updatedFields: array<int, string>}|WP_Error
     */
    public static function mergeLocationUpdatePayload(array $existing, array $input)
    {
        $payload = array(
            'name'             => isset($existing['name']) ? McpDataHelper::toString($existing['name']) : '',
            'address'          => isset($existing['address']) ? McpDataHelper::toString($existing['address']) : '',
            'status'           => isset($existing['status']) ? McpDataHelper::toString($existing['status'], 'visible') : 'visible',
            'phone'            => isset($existing['phone']) ? McpDataHelper::toString($existing['phone']) : '',
            'description'      => isset($existing['description']) ? McpDataHelper::toString($existing['description']) : '',
            'latitude'         => isset($existing['latitude']) && is_numeric($existing['latitude'])
                ? (float) $existing['latitude']
                : 0.0,
            'longitude'        => isset($existing['longitude']) && is_numeric($existing['longitude'])
                ? (float) $existing['longitude']
                : 0.0,
            'pin'              => isset($existing['pin']) ? $existing['pin'] : null,
            'pictureFullPath'  => isset($existing['pictureFullPath']) ? $existing['pictureFullPath'] : null,
            'pictureThumbPath' => isset($existing['pictureThumbPath']) ? $existing['pictureThumbPath'] : null,
            'translations'     => isset($existing['translations']) ? $existing['translations'] : null,
            'countryPhoneIso'  => isset($existing['countryPhoneIso']) ? $existing['countryPhoneIso'] : null,
        );

        $updatedFields = array();

        if (array_key_exists('name', $input)) {
            $name = sanitize_text_field(trim(McpDataHelper::toString($input['name'])));
            if ($name === '') {
                return new WP_Error(
                    'amelia_invalid_location',
                    __('Location name cannot be empty.', 'ameliabooking'),
                    array('status' => 400)
                );
            }
            $payload['name'] = $name;
            $updatedFields[] = 'name';
        }

        if (array_key_exists('address', $input)) {
            $address = sanitize_text_field(trim(McpDataHelper::toString($input['address'])));
            if ($address === '') {
                return new WP_Error(
                    'amelia_invalid_location',
                    __('Location address cannot be empty.', 'ameliabooking'),
                    array('status' => 400)
                );
            }
            $payload['address'] = $address;
            $updatedFields[]    = 'address';
        }

        if (array_key_exists('phone', $input)) {
            $phone            = sanitize_text_field(trim(McpDataHelper::toString($input['phone'])));
            $payload['phone'] = $phone;
            if ($phone === '') {
                $payload['countryPhoneIso'] = null;
            }
            $updatedFields[] = 'phone';
        }

        if (array_key_exists('description', $input)) {
            $payload['description'] = sanitize_textarea_field(McpDataHelper::toString($input['description']));
            $updatedFields[]        = 'description';
        }

        if (array_key_exists('latitude', $input)) {
            if (!is_numeric($input['latitude'])) {
                return new WP_Error(
                    'amelia_invalid_coordinates',
                    __('latitude must be a valid number between -90 and 90 (non-zero).', 'ameliabooking'),
                    array('status' => 400)
                );
            }
            $lat = (float) $input['latitude'];
            if ($lat < -90.0 || $lat > 90.0 || $lat === 0.0) {
                return new WP_Error(
                    'amelia_invalid_coordinates',
                    __('latitude must be between -90 and 90 and non-zero.', 'ameliabooking'),
                    array('status' => 400)
                );
            }
            $payload['latitude'] = $lat;
            $updatedFields[]     = 'latitude';
        }

        if (array_key_exists('longitude', $input)) {
            if (!is_numeric($input['longitude'])) {
                return new WP_Error(
                    'amelia_invalid_coordinates',
                    __('longitude must be a valid number between -180 and 180 (non-zero).', 'ameliabooking'),
                    array('status' => 400)
                );
            }
            $lng = (float) $input['longitude'];
            if ($lng < -180.0 || $lng > 180.0 || $lng === 0.0) {
                return new WP_Error(
                    'amelia_invalid_coordinates',
                    __('longitude must be between -180 and 180 and non-zero.', 'ameliabooking'),
                    array('status' => 400)
                );
            }
            $payload['longitude'] = $lng;
            $updatedFields[]      = 'longitude';
        }

        if (array_key_exists('status', $input)) {
            $status = McpDataHelper::toString($input['status']);
            if (!in_array($status, array('visible', 'hidden'), true)) {
                return new WP_Error(
                    'amelia_invalid_location',
                    __('status must be "visible" or "hidden".', 'ameliabooking'),
                    array('status' => 400)
                );
            }
            $payload['status'] = $status;
            $updatedFields[]   = 'status';
        }

        if (array_key_exists('pin', $input)) {
            $pin            = sanitize_url(trim(McpDataHelper::toString($input['pin'])));
            $payload['pin'] = $pin !== '' ? $pin : null;
            $updatedFields[] = 'pin';
        }

        if ($updatedFields === array()) {
            return new WP_Error(
                'amelia_empty_update',
                __('Provide at least one location field to update.', 'ameliabooking'),
                array('status' => 400)
            );
        }

        return array(
            'payload'       => $payload,
            'updatedFields' => $updatedFields,
        );
    }
}
