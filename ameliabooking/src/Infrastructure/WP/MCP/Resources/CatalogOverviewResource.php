<?php

/**
 * @copyright © Melograno Ventures. All rights reserved.
 * @licence   See LICENCE.md for license details.
 */

declare(strict_types=1);

namespace AmeliaBooking\Infrastructure\WP\MCP\Resources;

use AmeliaBooking\Application\Controller\User\Provider\GetProvidersController;
use AmeliaBooking\Domain\Collection\AbstractCollection;
use AmeliaBooking\Infrastructure\WP\MCP\Abilities\AbstractAmeliaAbility;
use AmeliaBooking\Infrastructure\WP\MCP\Support\McpApplicationInvoker;
use AmeliaBooking\Infrastructure\WP\MCP\Support\McpDataHelper;
use AmeliaBooking\Infrastructure\WP\MCP\Support\McpPermissions;
use Throwable;
use WP_Error;

class CatalogOverviewResource extends AbstractAmeliaAbility
{
    public const URI = 'amelia://catalog/overview';

    private const MAX_ITEMS_PER_SECTION = 200;

    public function getName(): string
    {
        return 'amelia/catalog-overview';
    }

    protected function getLabel(): string
    {
        return __('Amelia Catalog Overview', 'ameliabooking');
    }

    protected function getDescription(): string
    {
        if (!McpPermissions::isLocationsAvailable()) {
            return __(
                'Single-read compact tree of Amelia categories, services (prices & durations),' .
                ' and active employees with their assigned service IDs. Saves calling multiple list-* tools.',
                'ameliabooking'
            );
        }

        return __(
            'Single-read compact tree of Amelia categories, services (prices & durations), locations,' .
            ' and active employees with their assigned service IDs. Saves calling multiple list-* tools.',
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
    protected function getAnnotations(): array
    {
        return array(
            'audience' => array('assistant'),
            'priority' => 0.8,
        );
    }

    /**
     * @return array<string, mixed>
     */
    protected function getMcpMeta(): array
    {
        return array(
            'public'   => true,
            'type'     => 'resource',
            'uri'      => self::URI,
            'mimeType' => 'application/json',
        );
    }

    /**
     * @return array<string, mixed>
     */
    protected function getInputSchema(): array
    {
        return array();
    }

    /**
     * @return array<string, mixed>
     */
    protected function getOutputSchema(): array
    {
        $includeLocations = McpPermissions::isLocationsAvailable();

        $countsProps = array(
            'categories' => array('type' => 'integer'),
            'services'   => array('type' => 'integer'),
        );
        if ($includeLocations) {
            $countsProps['locations'] = array('type' => 'integer');
        }
        $countsProps['employees'] = array('type' => 'integer');

        $employeeProps = array(
            'id'        => array('type' => 'integer'),
            'firstName' => array('type' => 'string'),
            'lastName'  => array('type' => 'string'),
            'status'    => array('type' => 'string'),
        );
        if ($includeLocations) {
            $employeeProps['locationId'] = array('type' => array('integer', 'null'));
        }
        $employeeProps['serviceIds'] = array(
            'type'  => 'array',
            'items' => array('type' => 'integer'),
        );

        $properties = array(
            'counts'     => array(
                'type'       => 'object',
                'properties' => $countsProps,
            ),
            'categories' => array(
                'type'  => 'array',
                'items' => array(
                    'type'       => 'object',
                    'properties' => array(
                        'id'       => array('type' => 'integer'),
                        'name'     => array('type' => 'string'),
                        'status'   => array('type' => 'string'),
                        'services' => array(
                            'type'  => 'array',
                            'items' => array(
                                'type'       => 'object',
                                'properties' => array(
                                    'id'          => array('type' => 'integer'),
                                    'name'        => array('type' => 'string'),
                                    'duration'    => array('type' => 'integer'),
                                    'price'       => array('type' => 'number'),
                                    'maxCapacity' => array('type' => 'integer'),
                                    'status'      => array('type' => 'string'),
                                ),
                            ),
                        ),
                    ),
                ),
            ),
        );

        if ($includeLocations) {
            $properties['locations'] = array(
                'type'  => 'array',
                'items' => array(
                    'type'       => 'object',
                    'properties' => array(
                        'id'      => array('type' => 'integer'),
                        'name'    => array('type' => 'string'),
                        'address' => array('type' => array('string', 'null')),
                        'status'  => array('type' => 'string'),
                    ),
                ),
            );
        }

        $properties['employees'] = array(
            'type'  => 'array',
            'items' => array(
                'type'       => 'object',
                'properties' => $employeeProps,
            ),
        );

        return array(
            'type'       => 'object',
            'properties' => $properties,
        );
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function execute(array $input = array()): array
    {
        $rawCategories = array();
        $rawServices   = array();
        $rawLocations  = array();
        $rawEmployees  = array();

        try {
            $container = McpApplicationInvoker::getContainer();

            if ($container->has('domain.bookable.category.repository')) {
                $catCollection = $container->get('domain.bookable.category.repository')->getAllIndexedById();
                if ($catCollection instanceof AbstractCollection) {
                    $rawCategories = $catCollection->toArray();
                }
            }

            if ($container->has('domain.bookable.service.repository')) {
                $svcCollection = $container->get('domain.bookable.service.repository')->getAllArrayIndexedById();
                if ($svcCollection instanceof AbstractCollection) {
                    $rawServices = $svcCollection->toArray();
                }
            }

            if ($container->has('domain.locations.repository') && McpPermissions::canReadLocations()) {
                $locCollection = $container->get('domain.locations.repository')->getAllOrderedByName();
                if ($locCollection instanceof AbstractCollection) {
                    $rawLocations = $locCollection->toArray();
                }
            }

            if (McpPermissions::canReadEmployees()) {
                $provData = McpApplicationInvoker::invoke(
                    GetProvidersController::class,
                    array('page' => 1, 'limit' => self::MAX_ITEMS_PER_SECTION),
                    array(),
                    'GET'
                );
                if (!$provData instanceof WP_Error && is_array($provData) && isset($provData['users']) && is_array($provData['users'])) {
                    $rawEmployees = $provData['users'];
                }
            }
        } catch (Throwable $e) {
            // Return partial/empty overview cleanly on unexpected repository failure.
        }

        return self::projectCatalogOverview($rawCategories, $rawServices, $rawLocations, $rawEmployees, McpPermissions::isLocationsAvailable());
    }

    public function checkPermission(): bool
    {
        return McpPermissions::canListServices();
    }

    /**
     * @param array<int|string, mixed> $rawCategories
     * @param array<int|string, mixed> $rawServices
     * @param array<int|string, mixed> $rawLocations
     * @param array<int|string, mixed> $rawEmployees
     * @param bool                     $includeLocations
     * @return array<string, mixed>
     */
    public static function projectCatalogOverview(
        array $rawCategories,
        array $rawServices,
        array $rawLocations,
        array $rawEmployees,
        bool $includeLocations = true
    ): array {
        $servicesByCategory = array();
        $totalServicesCount = 0;

        foreach (array_slice(array_values($rawServices), 0, self::MAX_ITEMS_PER_SECTION) as $svc) {
            if (!is_array($svc)) {
                continue;
            }
            $catId = isset($svc['categoryId']) ? McpDataHelper::toInt($svc['categoryId']) : 0;
            if (!isset($servicesByCategory[$catId])) {
                $servicesByCategory[$catId] = array();
            }
            $servicesByCategory[$catId][] = array(
                'id'          => isset($svc['id']) ? McpDataHelper::toInt($svc['id']) : 0,
                'name'        => isset($svc['name']) ? McpDataHelper::toString($svc['name']) : '',
                'duration'    => isset($svc['duration']) ? McpDataHelper::toInt($svc['duration']) : 0,
                'price'       => isset($svc['price']) ? McpDataHelper::toFloat($svc['price']) : 0.0,
                'maxCapacity' => isset($svc['maxCapacity']) ? McpDataHelper::toInt($svc['maxCapacity'], 1) : 1,
                'status'      => isset($svc['status']) ? McpDataHelper::toString($svc['status'], 'visible') : 'visible',
            );
            $totalServicesCount++;
        }

        $categories = array();
        foreach (array_slice(array_values($rawCategories), 0, self::MAX_ITEMS_PER_SECTION) as $cat) {
            if (!is_array($cat)) {
                continue;
            }
            $catId = isset($cat['id']) ? McpDataHelper::toInt($cat['id']) : 0;

            $nestedServices = isset($servicesByCategory[$catId]) ? $servicesByCategory[$catId] : array();
            if ($nestedServices === array() && isset($cat['serviceList']) && is_array($cat['serviceList'])) {
                $nestedServices = McpDataHelper::mapList($cat['serviceList'], static function ($s) {
                    return array(
                        'id'          => isset($s['id']) ? McpDataHelper::toInt($s['id']) : 0,
                        'name'        => isset($s['name']) ? McpDataHelper::toString($s['name']) : '',
                        'duration'    => isset($s['duration']) ? McpDataHelper::toInt($s['duration']) : 0,
                        'price'       => isset($s['price']) ? McpDataHelper::toFloat($s['price']) : 0.0,
                        'maxCapacity' => isset($s['maxCapacity']) ? McpDataHelper::toInt($s['maxCapacity'], 1) : 1,
                        'status'      => isset($s['status']) ? McpDataHelper::toString($s['status'], 'visible') : 'visible',
                    );
                });
                $totalServicesCount += count($nestedServices);
            }

            $categories[] = array(
                'id'       => $catId,
                'name'     => isset($cat['name']) ? McpDataHelper::toString($cat['name']) : '',
                'status'   => isset($cat['status']) ? McpDataHelper::toString($cat['status'], 'visible') : 'visible',
                'services' => $nestedServices,
            );
        }

        $locations = McpDataHelper::mapList(
            array_slice(array_values($rawLocations), 0, self::MAX_ITEMS_PER_SECTION),
            static function ($loc) {
                return array(
                    'id'      => isset($loc['id']) ? McpDataHelper::toInt($loc['id']) : 0,
                    'name'    => isset($loc['name']) ? McpDataHelper::toString($loc['name']) : '',
                    'address' => isset($loc['address']) ? McpDataHelper::toNullableString($loc['address']) : null,
                    'status'  => isset($loc['status']) ? McpDataHelper::toString($loc['status'], 'visible') : 'visible',
                );
            }
        );

        $employees = McpDataHelper::mapList(
            array_slice(array_values($rawEmployees), 0, self::MAX_ITEMS_PER_SECTION),
            static function ($emp) use ($includeLocations) {
                $svcIds = array();
                if (isset($emp['serviceList']) && is_array($emp['serviceList'])) {
                    foreach ($emp['serviceList'] as $s) {
                        if (is_array($s) && isset($s['id'])) {
                            $parsed = McpDataHelper::toInt($s['id']);
                            if ($parsed > 0) {
                                $svcIds[] = $parsed;
                            }
                        }
                    }
                }

                $projected = array(
                    'id'        => isset($emp['id']) ? McpDataHelper::toInt($emp['id']) : 0,
                    'firstName' => isset($emp['firstName']) ? McpDataHelper::toString($emp['firstName']) : '',
                    'lastName'  => isset($emp['lastName']) ? McpDataHelper::toString($emp['lastName']) : '',
                    'status'    => isset($emp['status']) ? McpDataHelper::toString($emp['status'], 'visible') : 'visible',
                );
                if ($includeLocations) {
                    $projected['locationId'] = isset($emp['locationId']) ? McpDataHelper::toNullableId($emp['locationId']) : null;
                }
                $projected['serviceIds'] = array_values(array_unique($svcIds));

                return $projected;
            }
        );

        if (!$includeLocations) {
            return array(
                'counts'     => array(
                    'categories' => count($categories),
                    'services'   => $totalServicesCount,
                    'employees'  => count($employees),
                ),
                'categories' => $categories,
                'employees'  => $employees,
            );
        }

        return array(
            'counts'     => array(
                'categories' => count($categories),
                'services'   => $totalServicesCount,
                'locations'  => count($locations),
                'employees'  => count($employees),
            ),
            'categories' => $categories,
            'locations'  => $locations,
            'employees'  => $employees,
        );
    }
}
