<?php

/**
 * @copyright © Melograno Ventures. All rights reserved.
 * @licence   See LICENCE.md for license details.
 */

declare(strict_types=1);

namespace AmeliaBooking\Infrastructure\WP\MCP\Abilities\Location;

use AmeliaBooking\Application\Controller\Location\GetLocationsController;
use AmeliaBooking\Infrastructure\WP\MCP\Abilities\AbstractAmeliaAbility;
use AmeliaBooking\Infrastructure\WP\MCP\Support\McpApplicationInvoker;
use AmeliaBooking\Infrastructure\WP\MCP\Support\McpDataHelper;
use AmeliaBooking\Infrastructure\WP\MCP\Support\McpPermissions;
use WP_Error;

class ListLocationsAbility extends AbstractAmeliaAbility
{
    public function getName(): string
    {
        return 'amelia/list-locations';
    }

    protected function getLabel(): string
    {
        return __('List Locations', 'ameliabooking');
    }

    protected function getDescription(): string
    {
        return __(
            'Use when the user asks about business locations, branches, addresses, or where services take place.' .
            ' Returns location IDs, names, addresses, phones, coordinates, and status.' .
            ' Results are paginated (use page and limit; default 25 per page) and can be filtered by search or service IDs.',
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
                    'description' => 'Number of locations per page (default 25, max 500). Use with page for pagination.',
                ),
                'page'     => array(
                    'type'        => 'integer',
                    'minimum'     => 1,
                    'description' => 'Page number for pagination (default 1)',
                ),
                'search'   => array(
                    'type'        => 'string',
                    'description' => 'Search locations by name, address, or ID',
                ),
                'services' => array(
                    'type'        => 'array',
                    'items'       => array('type' => 'integer'),
                    'description' => 'Filter locations where these service IDs are offered. Use amelia/list-services to find IDs.',
                ),
                'status'   => array(
                    'type'        => 'string',
                    'enum'        => array('visible', 'hidden'),
                    'description' => 'Filter locations by visibility status ("visible" or "hidden").',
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
                'locations'     => array(
                    'type'  => 'array',
                    'items' => array(
                        'type'       => 'object',
                        'properties' => array(
                            'id'          => array('type' => 'integer', 'description' => 'Location ID'),
                            'name'        => array('type' => 'string'),
                            'status'      => array('type' => 'string', 'description' => '"visible" or "hidden"'),
                            'address'     => array('type' => array('string', 'null')),
                            'phone'       => array('type' => array('string', 'null')),
                            'description' => array('type' => array('string', 'null')),
                            'latitude'    => array('type' => array('number', 'null')),
                            'longitude'   => array('type' => array('number', 'null')),
                        ),
                    ),
                ),
                'countFiltered' => array('type' => 'integer'),
                'countTotal'    => array('type' => 'integer'),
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

        if (!empty($input['search'])) {
            $params['search'] = sanitize_text_field((string) $input['search']);
        }
        if (!empty($input['services'])) {
            $params['services'] = array_map('intval', (array) $input['services']);
        }
        if (!empty($input['status']) && in_array($input['status'], array('visible', 'hidden'), true)) {
            $params['status'] = (string) $input['status'];
        }

        $data = McpApplicationInvoker::invoke(
            GetLocationsController::class,
            $params,
            array(),
            'GET'
        );

        if ($data instanceof WP_Error) {
            return $data;
        }

        $data      = is_array($data) ? $data : array();
        $locations = self::projectLocations(isset($data['locations']) ? $data['locations'] : array());

        return array(
            'locations'     => $locations,
            'countFiltered' => isset($data['countFiltered']) ? (int) $data['countFiltered'] : count($locations),
            'countTotal'    => isset($data['countTotal']) ? (int) $data['countTotal'] : count($locations),
        );
    }

    public function checkPermission(): bool
    {
        return McpPermissions::canReadLocations();
    }

    /**
     * @param mixed $locations
     * @return array<int, array<string, mixed>>
     */
    public static function projectLocations($locations): array
    {
        return McpDataHelper::mapList($locations, function ($location) {
            return array(
                'id'          => isset($location['id']) ? (int) $location['id'] : 0,
                'name'        => isset($location['name']) ? (string) $location['name'] : '',
                'status'      => isset($location['status']) ? (string) $location['status'] : '',
                'address'     => !empty($location['address']) ? (string) $location['address'] : null,
                'phone'       => !empty($location['phone']) ? (string) $location['phone'] : null,
                'description' => !empty($location['description']) ? (string) $location['description'] : null,
                'latitude'    => isset($location['latitude']) && is_numeric($location['latitude'])
                    ? (float) $location['latitude']
                    : null,
                'longitude'   => isset($location['longitude']) && is_numeric($location['longitude'])
                    ? (float) $location['longitude']
                    : null,
            );
        });
    }
}
