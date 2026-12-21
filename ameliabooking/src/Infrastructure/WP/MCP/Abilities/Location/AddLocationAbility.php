<?php

/**
 * @copyright © Melograno Ventures. All rights reserved.
 * @licence   See LICENCE.md for license details.
 */

declare(strict_types=1);

namespace AmeliaBooking\Infrastructure\WP\MCP\Abilities\Location;

use AmeliaBooking\Application\Controller\Location\AddLocationController;
use AmeliaBooking\Infrastructure\WP\MCP\Abilities\AbstractAmeliaAbility;
use AmeliaBooking\Infrastructure\WP\MCP\Support\McpApplicationInvoker;
use AmeliaBooking\Infrastructure\WP\MCP\Support\McpDataHelper;
use AmeliaBooking\Infrastructure\WP\MCP\Support\McpPermissions;
use WP_Error;

class AddLocationAbility extends AbstractAmeliaAbility
{
    public const DEFAULT_LATITUDE = 40.7484405;

    public const DEFAULT_LONGITUDE = -73.9878531;

    public function getName(): string
    {
        return 'amelia/add-location';
    }

    protected function getLabel(): string
    {
        return __('Add Location', 'ameliabooking');
    }

    protected function getDescription(): string
    {
        return __(
            'Use when the user wants to add, create, or register a new business location, branch, or venue.' .
            ' ALWAYS confirm the location name and address with the user before calling this ability.' .
            ' Latitude and longitude are optional — when omitted, standard fallback map coordinates are applied automatically.',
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
                'name'        => array(
                    'type'        => 'string',
                    'description' => 'Location name (required), e.g. "Downtown Studio". Confirm with the user before submitting.',
                ),
                'address'     => array(
                    'type'        => 'string',
                    'description' => 'Street address and city (required). Confirm with the user before submitting.',
                ),
                'phone'       => array(
                    'type'        => 'string',
                    'description' => 'Location contact phone number (optional).',
                ),
                'description' => array(
                    'type'        => 'string',
                    'description' => 'Location description or directions (optional).',
                ),
                'latitude'    => array(
                    'type'        => 'number',
                    'minimum'     => -90,
                    'maximum'     => 90,
                    'description' => 'Map latitude (-90 to 90, non-zero). Optional; defaults to standard fallback coordinates when omitted.',
                ),
                'longitude'   => array(
                    'type'        => 'number',
                    'minimum'     => -180,
                    'maximum'     => 180,
                    'description' => 'Map longitude (-180 to 180, non-zero). Optional; defaults to standard fallback coordinates when omitted.',
                ),
                'status'      => array(
                    'type'        => 'string',
                    'enum'        => array('visible', 'hidden'),
                    'description' => 'Visibility status ("visible" or "hidden"). Default: "visible".',
                ),
                'pin'         => array(
                    'type'        => 'string',
                    'description' => 'Optional custom map pin icon URL.',
                ),
            ),
            'required'             => array('name', 'address'),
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
                'location'        => array(
                    'type'        => 'object',
                    'description' => 'The newly created location',
                    'properties'  => array(
                        'id'          => array('type' => 'integer', 'description' => 'Assigned location ID'),
                        'name'        => array('type' => 'string'),
                        'status'      => array('type' => 'string'),
                        'address'     => array('type' => 'string'),
                        'phone'       => array('type' => array('string', 'null')),
                        'description' => array('type' => array('string', 'null')),
                        'latitude'    => array('type' => 'number'),
                        'longitude'   => array('type' => 'number'),
                    ),
                ),
                'appliedDefaults' => array(
                    'type'       => 'object',
                    'properties' => array(
                        'coordinatesDefaulted' => array(
                            'type'        => 'boolean',
                            'description' => 'True when fallback map coordinates were applied because latitude/longitude were omitted',
                        ),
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
        $name    = isset($input['name']) ? sanitize_text_field(McpDataHelper::toString($input['name'])) : '';
        $address = isset($input['address']) ? sanitize_text_field(McpDataHelper::toString($input['address'])) : '';

        if ($name === '' || $address === '') {
            return new WP_Error(
                'amelia_invalid_location',
                __('Both location name and address are required.', 'ameliabooking'),
                array('status' => 400)
            );
        }

        $coords = self::resolveCoordinates(
            isset($input['latitude']) ? $input['latitude'] : null,
            isset($input['longitude']) ? $input['longitude'] : null
        );
        if ($coords instanceof WP_Error) {
            return $coords;
        }

        $rawStatus = isset($input['status']) ? McpDataHelper::toString($input['status']) : '';
        $status    = in_array($rawStatus, array('visible', 'hidden'), true) ? $rawStatus : 'visible';
        $phone     = isset($input['phone']) ? sanitize_text_field(McpDataHelper::toString($input['phone'])) : '';
        $desc      = isset($input['description']) ? sanitize_textarea_field(McpDataHelper::toString($input['description'])) : '';

        $body = array(
            'name'        => $name,
            'address'     => $address,
            'status'      => $status,
            'phone'       => $phone,
            'description' => $desc,
            'latitude'    => $coords['latitude'],
            'longitude'   => $coords['longitude'],
        );

        $pin = isset($input['pin']) ? sanitize_url(McpDataHelper::toString($input['pin'])) : '';
        if ($pin !== '') {
            $body['pin'] = $pin;
        }

        $data = McpApplicationInvoker::invoke(AddLocationController::class, $body);
        if ($data instanceof WP_Error) {
            return $data;
        }

        $data     = is_array($data) ? $data : array();
        $location = isset($data['location']) && is_array($data['location']) ? $data['location'] : array();

        return array(
            'location'        => array(
                'id'          => isset($location['id']) ? McpDataHelper::toInt($location['id']) : 0,
                'name'        => isset($location['name']) ? McpDataHelper::toString($location['name'], $name) : $name,
                'status'      => isset($location['status']) ? McpDataHelper::toString($location['status'], $status) : $status,
                'address'     => isset($location['address']) ? McpDataHelper::toString($location['address'], $address) : $address,
                'phone'       => array_key_exists('phone', $location)
                    ? McpDataHelper::toNullableString($location['phone'])
                    : ($phone !== '' ? $phone : null),
                'description' => array_key_exists('description', $location)
                    ? McpDataHelper::toNullableString($location['description'])
                    : ($desc !== '' ? $desc : null),
                'latitude'    => isset($location['latitude']) && is_numeric($location['latitude'])
                    ? McpDataHelper::toFloat($location['latitude'])
                    : $coords['latitude'],
                'longitude'   => isset($location['longitude']) && is_numeric($location['longitude'])
                    ? McpDataHelper::toFloat($location['longitude'])
                    : $coords['longitude'],
            ),
            'appliedDefaults' => array(
                'coordinatesDefaulted' => $coords['defaulted'],
            ),
        );
    }

    public function checkPermission(): bool
    {
        return McpPermissions::canWriteLocations();
    }

    /**
     * @param mixed $latitude
     * @param mixed $longitude
     * @return array{latitude: float, longitude: float, defaulted: bool}|WP_Error
     */
    public static function resolveCoordinates($latitude, $longitude)
    {
        if ($latitude === null && $longitude === null) {
            return array(
                'latitude'  => self::DEFAULT_LATITUDE,
                'longitude' => self::DEFAULT_LONGITUDE,
                'defaulted' => true,
            );
        }

        if ($latitude === null || $longitude === null || !is_numeric($latitude) || !is_numeric($longitude)) {
            return new WP_Error(
                'amelia_invalid_coordinates',
                __('Provide both latitude and longitude as valid numbers, or omit both to use defaults.', 'ameliabooking'),
                array('status' => 400)
            );
        }

        $lat = (float) $latitude;
        $lng = (float) $longitude;

        if ($lat < -90.0 || $lat > 90.0 || $lng < -180.0 || $lng > 180.0 || $lat === 0.0 || $lng === 0.0) {
            return new WP_Error(
                'amelia_invalid_coordinates',
                __('Latitude must be between -90 and 90 and longitude between -180 and 180 (non-zero).', 'ameliabooking'),
                array('status' => 400)
            );
        }

        return array(
            'latitude'  => $lat,
            'longitude' => $lng,
            'defaulted' => false,
        );
    }
}
