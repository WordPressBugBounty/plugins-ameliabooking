<?php

/**
 * @copyright © Melograno Ventures. All rights reserved.
 * @licence   See LICENCE.md for license details.
 */

declare(strict_types=1);

namespace AmeliaBooking\Infrastructure\WP\MCP\Abilities\Extra;

use AmeliaBooking\Domain\Collection\AbstractCollection;
use AmeliaBooking\Infrastructure\WP\MCP\Abilities\AbstractAmeliaAbility;
use AmeliaBooking\Infrastructure\WP\MCP\Support\McpApplicationInvoker;
use AmeliaBooking\Infrastructure\WP\MCP\Support\McpDataHelper;
use AmeliaBooking\Infrastructure\WP\MCP\Support\McpPermissions;
use WP_Error;

class ListExtrasAbility extends AbstractAmeliaAbility
{
    public function getName(): string
    {
        return 'amelia/list-extras';
    }

    protected function getLabel(): string
    {
        return __('List Service Extras', 'ameliabooking');
    }

    protected function getDescription(): string
    {
        return __(
            'Use when the user asks about service add-ons / extras, or before calling amelia/create-appointment'
            . ' with extras or amelia/update-extra. Optionally filter by serviceId or search keyword.'
            . ' Results are paginated (default 25 per page).',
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
                'serviceId' => array(
                    'type'        => 'integer',
                    'minimum'     => 1,
                    'description' => 'Optional service ID to filter extras belonging to a specific service.',
                ),
                'search'    => array(
                    'type'        => 'string',
                    'description' => 'Optional keyword filter matching extra name or description.',
                ),
                'page'      => array(
                    'type'        => 'integer',
                    'minimum'     => 1,
                    'description' => 'Page number for pagination (default 1).',
                ),
                'limit'     => array(
                    'type'        => 'integer',
                    'minimum'     => 1,
                    'maximum'     => 500,
                    'description' => 'Number of extras per page (default 25, max 500).',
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
                'extras'        => array(
                    'type'  => 'array',
                    'items' => array(
                        'type'       => 'object',
                        'properties' => array(
                            'id'              => array('type' => 'integer'),
                            'serviceId'       => array('type' => 'integer'),
                            'name'            => array('type' => 'string'),
                            'description'     => array('type' => array('string', 'null')),
                            'price'           => array('type' => 'number'),
                            'maxQuantity'     => array('type' => 'integer'),
                            'duration'        => array('type' => 'integer', 'description' => 'Duration in seconds (0 if none)'),
                            'position'        => array('type' => 'integer'),
                            'aggregatedPrice' => array('type' => 'boolean'),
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
        if (!McpPermissions::isExtrasAvailable()) {
            return new WP_Error(
                'amelia_feature_unavailable',
                __('Service extras are not available or enabled in your current Amelia setup.', 'ameliabooking'),
                array('status' => 403)
            );
        }

        $extraRepo  = McpApplicationInvoker::getContainer()->get('domain.bookable.extra.repository');
        $collection = $extraRepo->getAll();
        $rawItems   = $collection instanceof AbstractCollection ? $collection->toArray() : array();

        $serviceId = isset($input['serviceId']) ? McpDataHelper::toInt($input['serviceId']) : 0;
        $search    = isset($input['search']) ? strtolower(trim(sanitize_text_field(McpDataHelper::toString($input['search'])))) : '';
        $paging    = McpDataHelper::getListPaginationParams($input);

        return self::filterAndPaginateExtras($rawItems, $serviceId, $search, $paging['page'], $paging['limit']);
    }

    public function checkPermission(): bool
    {
        return McpPermissions::canReadExtras();
    }

    /**
     * @param mixed $rawItems
     * @return array{extras: array<int, array<string, mixed>>, countFiltered: int, countTotal: int}
     */
    public static function filterAndPaginateExtras(
        $rawItems,
        int $serviceId,
        string $search,
        int $page,
        int $limit
    ): array {
        $all = McpDataHelper::mapList($rawItems, array(self::class, 'projectExtra'));
        usort($all, static function (array $a, array $b): int {
            if ((int) $a['serviceId'] !== (int) $b['serviceId']) {
                return (int) $a['serviceId'] - (int) $b['serviceId'];
            }
            if ((int) $a['position'] !== (int) $b['position']) {
                return (int) $a['position'] - (int) $b['position'];
            }

            return (int) $a['id'] - (int) $b['id'];
        });

        $countTotal = count($all);
        $filtered   = array_values(array_filter($all, static function (array $extra) use ($serviceId, $search): bool {
            if ($serviceId > 0 && (int) $extra['serviceId'] !== $serviceId) {
                return false;
            }
            if ($search !== '') {
                $haystack = strtolower($extra['name'] . ' ' . ($extra['description'] ?? ''));
                if (strpos($haystack, $search) === false) {
                    return false;
                }
            }

            return true;
        }));

        $countFiltered = count($filtered);
        $offset        = max(0, ($page - 1) * $limit);
        $sliced        = array_slice($filtered, $offset, $limit);

        return array(
            'extras'        => $sliced,
            'countFiltered' => $countFiltered,
            'countTotal'    => $countTotal,
        );
    }

    /**
     * @param array<string, mixed> $extra
     * @return array<string, mixed>
     */
    public static function projectExtra(array $extra): array
    {
        return array(
            'id'              => isset($extra['id']) ? McpDataHelper::toInt($extra['id']) : 0,
            'serviceId'       => isset($extra['serviceId']) ? McpDataHelper::toInt($extra['serviceId']) : 0,
            'name'            => isset($extra['name']) ? McpDataHelper::toString($extra['name']) : '',
            'description'     => !empty($extra['description']) ? McpDataHelper::toString($extra['description']) : null,
            'price'           => isset($extra['price']) ? McpDataHelper::toFloat($extra['price']) : 0.0,
            'maxQuantity'     => isset($extra['maxQuantity']) ? max(1, McpDataHelper::toInt($extra['maxQuantity'], 1)) : 1,
            'duration'        => isset($extra['duration']) ? max(0, McpDataHelper::toInt($extra['duration'])) : 0,
            'position'        => isset($extra['position']) ? max(1, McpDataHelper::toInt($extra['position'], 1)) : 1,
            'aggregatedPrice' => array_key_exists('aggregatedPrice', $extra) && $extra['aggregatedPrice'] !== null
                ? McpDataHelper::toBool($extra['aggregatedPrice'], true)
                : true,
        );
    }
}
