<?php

/**
 * @copyright © Melograno Ventures. All rights reserved.
 * @licence   See LICENCE.md for license details.
 */

declare(strict_types=1);

namespace AmeliaBooking\Infrastructure\WP\MCP\Abilities\Category;

use AmeliaBooking\Application\Controller\Bookable\Category\GetCategoriesController;
use AmeliaBooking\Infrastructure\WP\MCP\Abilities\AbstractAmeliaAbility;
use AmeliaBooking\Infrastructure\WP\MCP\Support\McpApplicationInvoker;
use AmeliaBooking\Infrastructure\WP\MCP\Support\McpDataHelper;
use AmeliaBooking\Infrastructure\WP\MCP\Support\McpPermissions;
use WP_Error;

class ListCategoriesAbility extends AbstractAmeliaAbility
{
    public function getName(): string
    {
        return 'amelia/list-categories';
    }

    protected function getLabel(): string
    {
        return __('List Categories', 'ameliabooking');
    }

    protected function getDescription(): string
    {
        return __(
            'Use when the user asks about service categories, catalog groupings, or before calling' .
            ' amelia/add-service to find a valid categoryId. Returns categories with IDs, names, colors,' .
            ' display order, and the IDs/count of services in each category.' .
            ' Results are paginated (use page and limit; default 25 per page).',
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
                    'description' => 'Number of categories per page (default 25, max 500). Use with page for pagination.',
                ),
                'page'   => array(
                    'type'        => 'integer',
                    'minimum'     => 1,
                    'description' => 'Page number for pagination (default 1)',
                ),
                'search' => array(
                    'type'        => 'string',
                    'description' => 'Filter categories by name (case-insensitive substring match)',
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
                'categories'    => array(
                    'type'  => 'array',
                    'items' => array(
                        'type'       => 'object',
                        'properties' => array(
                            'id'           => array('type' => 'integer', 'description' => 'Category ID'),
                            'name'         => array('type' => 'string'),
                            'status'       => array('type' => 'string', 'description' => '"visible" or "hidden"'),
                            'position'     => array('type' => 'integer', 'description' => 'Display sort position'),
                            'color'        => array('type' => array('string', 'null'), 'description' => 'Hex color, e.g. "#1788FB"'),
                            'serviceCount' => array('type' => 'integer', 'description' => 'Number of services in this category'),
                            'serviceIds'   => array(
                                'type'        => 'array',
                                'items'       => array('type' => 'integer'),
                                'description' => 'IDs of services assigned to this category',
                            ),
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
        $pagination = McpDataHelper::getListPaginationParams($input);
        $search     = !empty($input['search']) ? sanitize_text_field((string) $input['search']) : '';

        $data = McpApplicationInvoker::invoke(
            GetCategoriesController::class,
            array(),
            array(),
            'GET'
        );

        if ($data instanceof WP_Error) {
            return $data;
        }

        $data          = is_array($data) ? $data : array();
        $rawCategories = isset($data['categories']) && is_array($data['categories']) ? $data['categories'] : array();
        $allProjected  = self::projectCategories($rawCategories, $search);
        $offset        = ($pagination['page'] - 1) * $pagination['limit'];
        $paged         = array_slice($allProjected, $offset, $pagination['limit']);

        return array(
            'categories'    => $paged,
            'countFiltered' => count($allProjected),
            'countTotal'    => count($rawCategories),
        );
    }

    public function checkPermission(): bool
    {
        return McpPermissions::canReadCategories();
    }

    /**
     * @param mixed  $categories
     * @param string $search
     * @return array<int, array<string, mixed>>
     */
    public static function projectCategories($categories, string $search = ''): array
    {
        $projected = McpDataHelper::mapList($categories, function ($category) {
            $serviceIds = array();
            if (!empty($category['serviceList']) && is_array($category['serviceList'])) {
                foreach ($category['serviceList'] as $service) {
                    if (is_array($service) && isset($service['id'])) {
                        $serviceIds[] = (int) $service['id'];
                    }
                }
            }

            return array(
                'id'           => isset($category['id']) ? (int) $category['id'] : 0,
                'name'         => isset($category['name']) ? (string) $category['name'] : '',
                'status'       => isset($category['status']) ? (string) $category['status'] : 'visible',
                'position'     => isset($category['position']) ? (int) $category['position'] : 1,
                'color'        => !empty($category['color']) ? (string) $category['color'] : null,
                'serviceCount' => count($serviceIds),
                'serviceIds'   => $serviceIds,
            );
        });

        if ($search === '') {
            return $projected;
        }

        $filtered = array_filter($projected, static function ($category) use ($search) {
            return stripos($category['name'], $search) !== false;
        });

        return array_values($filtered);
    }
}
