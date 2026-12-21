<?php

/**
 * @copyright © Melograno Ventures. All rights reserved.
 * @licence   See LICENCE.md for license details.
 */

declare(strict_types=1);

namespace AmeliaBooking\Infrastructure\WP\MCP\Abilities\Service;

use AmeliaBooking\Application\Controller\Bookable\Service\GetServicesController;
use AmeliaBooking\Infrastructure\WP\MCP\Abilities\AbstractAmeliaAbility;
use AmeliaBooking\Infrastructure\WP\MCP\Support\McpApplicationInvoker;
use AmeliaBooking\Infrastructure\WP\MCP\Support\McpDataHelper;
use AmeliaBooking\Infrastructure\WP\MCP\Support\McpPermissions;
use WP_Error;

class ListServicesAbility extends AbstractAmeliaAbility
{
    public function getName(): string
    {
        return 'amelia/list-services';
    }

    protected function getLabel(): string
    {
        return __('List Services', 'ameliabooking');
    }

    protected function getDescription(): string
    {
        return __(
            'Use when the user asks what services are available, what can be booked, appointment types,' .
            ' or pricing. Returns bookable services with IDs, durations, and prices.' .
            ' Results are paginated (use page and limit; default 25 per page).' .
            ' Call this first before amelia/check-availability or amelia/create-appointment.',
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
                'limit'  => array(
                    'type'        => 'integer',
                    'minimum'     => 1,
                    'maximum'     => 500,
                    'description' => 'Number of services per page (default 25, max 500). Use with page for pagination.',
                ),
                'page'   => array(
                    'type'        => 'integer',
                    'minimum'     => 1,
                    'description' => 'Page number for pagination (default 1)',
                ),
                'search' => array(
                    'type'        => 'string',
                    'description' => 'Search services by name',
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
                'services'             => array(
                    'type'  => 'array',
                    'items' => array(
                        'type'       => 'object',
                        'properties' => array(
                            'id'          => array('type' => 'integer', 'description' => 'Service ID'),
                            'name'        => array('type' => 'string'),
                            'description' => array('type' => array('string', 'null')),
                            'color'       => array('type' => 'string', 'description' => 'Hex color, e.g. "#1788FB"'),
                            'price'       => array('type' => 'number'),
                            'duration'    => array('type' => 'integer', 'description' => 'Duration in seconds'),
                            'minCapacity' => array('type' => 'integer'),
                            'maxCapacity' => array('type' => 'integer'),
                            'categoryId'  => array('type' => 'integer'),
                            'status'      => array('type' => 'string', 'description' => '"visible" or "hidden"'),
                            'show'        => array('type' => 'boolean'),
                            'extras'      => array(
                                'type'  => 'array',
                                'items' => array(
                                    'type'       => 'object',
                                    'properties' => array(
                                        'id'       => array('type' => 'integer'),
                                        'name'     => array('type' => 'string'),
                                        'price'    => array('type' => 'number'),
                                        'duration' => array('type' => 'integer'),
                                    ),
                                ),
                            ),
                        ),
                    ),
                ),
                'countFiltered'        => array('type' => 'integer'),
                'countTotalByCategory' => array('type' => 'integer'),
                'countTotal'           => array('type' => 'integer'),
            ),
        );
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>|WP_Error
     */
    public function execute(array $input)
    {
        $pagination = McpDataHelper::getListPaginationParams($input);
        $params     = array_merge(array('sort' => 'idAsc'), $pagination);

        $search = isset($input['search']) ? sanitize_text_field(McpDataHelper::toString($input['search'])) : '';
        if ($search !== '') {
            $params['search'] = $search;
        }

        $data = McpApplicationInvoker::invoke(
            GetServicesController::class,
            $params,
            array(),
            'GET'
        );

        if ($data instanceof WP_Error) {
            return $data;
        }

        $data     = is_array($data) ? $data : array();
        $services = self::projectServices(
            isset($data['services']) ? $data['services'] : array(),
            $pagination
        );

        return array(
            'services'             => $services,
            'countFiltered'        => isset($data['countFiltered'])
                ? McpDataHelper::toInt($data['countFiltered'])
                : count($services),
            'countTotalByCategory' => isset($data['countTotalByCategory'])
                ? McpDataHelper::toInt($data['countTotalByCategory'])
                : 0,
            'countTotal'           => isset($data['countTotal']) ? McpDataHelper::toInt($data['countTotal']) : 0,
        );
    }

    public function checkPermission(): bool
    {
        return McpPermissions::canListServices();
    }

    /**
     * @param mixed                       $services
     * @param array{page: int, limit: int} $pagination
     * @return array<int, array<string, mixed>>
     */
    public static function projectServices($services, array $pagination): array
    {
        $projected = McpDataHelper::mapList($services, function ($service) {
            return array(
                'id'          => isset($service['id']) ? McpDataHelper::toInt($service['id']) : 0,
                'name'        => isset($service['name']) ? McpDataHelper::toString($service['name']) : '',
                'description' => isset($service['description']) ? McpDataHelper::toNullableString($service['description']) : null,
                'color'       => isset($service['color']) ? McpDataHelper::toString($service['color']) : '',
                'price'       => isset($service['price']) ? McpDataHelper::toFloat($service['price']) : 0.0,
                'duration'    => isset($service['duration']) ? McpDataHelper::toInt($service['duration']) : 0,
                'minCapacity' => isset($service['minCapacity']) ? McpDataHelper::toInt($service['minCapacity'], 1) : 1,
                'maxCapacity' => isset($service['maxCapacity']) ? McpDataHelper::toInt($service['maxCapacity'], 1) : 1,
                'categoryId'  => isset($service['categoryId']) ? McpDataHelper::toInt($service['categoryId']) : 0,
                'status'      => isset($service['status']) ? McpDataHelper::toString($service['status']) : '',
                'show'        => isset($service['show']) ? McpDataHelper::toBool($service['show']) : false,
                'extras'      => McpDataHelper::mapList(
                    isset($service['extras']) ? $service['extras'] : array(),
                    function ($extra) {
                        return array(
                            'id'       => isset($extra['id']) ? McpDataHelper::toInt($extra['id']) : 0,
                            'name'     => isset($extra['name']) ? McpDataHelper::toString($extra['name']) : '',
                            'price'    => isset($extra['price']) ? McpDataHelper::toFloat($extra['price']) : 0.0,
                            'duration' => isset($extra['duration']) ? McpDataHelper::toInt($extra['duration']) : 0,
                        );
                    }
                ),
            );
        });

        if (count($projected) <= $pagination['limit']) {
            return $projected;
        }

        $offset = ($pagination['page'] - 1) * $pagination['limit'];

        return array_slice($projected, $offset, $pagination['limit']);
    }
}
