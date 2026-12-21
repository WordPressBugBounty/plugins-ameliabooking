<?php

/**
 * @copyright © Melograno Ventures. All rights reserved.
 * @licence   See LICENCE.md for license details.
 */

declare(strict_types=1);

namespace AmeliaBooking\Infrastructure\WP\MCP\Abilities\Category;

use AmeliaBooking\Application\Controller\Bookable\Category\UpdateCategoryController;
use AmeliaBooking\Domain\Entity\Bookable\Service\Category;
use AmeliaBooking\Infrastructure\Common\Exceptions\NotFoundException;
use AmeliaBooking\Infrastructure\WP\MCP\Abilities\AbstractAmeliaAbility;
use AmeliaBooking\Infrastructure\WP\MCP\Support\McpApplicationInvoker;
use AmeliaBooking\Infrastructure\WP\MCP\Support\McpDataHelper;
use AmeliaBooking\Infrastructure\WP\MCP\Support\McpPermissions;
use Throwable;
use WP_Error;

class UpdateCategoryAbility extends AbstractAmeliaAbility
{
    public function getName(): string
    {
        return 'amelia/update-category';
    }

    protected function getLabel(): string
    {
        return __('Update Service Category', 'ameliabooking');
    }

    protected function getDescription(): string
    {
        return __(
            'Use when the user wants to rename a service category, change its display order, color, or visibility'
            . ' ("visible" / "hidden"). Only pass the fields that should change — omitted fields are preserved.'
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
                'categoryId' => array(
                    'type'        => 'integer',
                    'minimum'     => 1,
                    'description' => 'Category ID to update (required). Use amelia/list-categories to find IDs.',
                ),
                'name'       => array(
                    'type'        => 'string',
                    'description' => 'Updated category name.',
                ),
                'status'     => array(
                    'type'        => 'string',
                    'enum'        => array('visible', 'hidden'),
                    'description' => 'Updated category visibility ("visible" or "hidden").',
                ),
                'position'   => array(
                    'type'        => 'integer',
                    'minimum'     => 1,
                    'description' => 'Updated 1-based display order position.',
                ),
                'color'      => array(
                    'type'        => 'string',
                    'description' => 'Updated hex color (e.g. "#1788FB").',
                ),
            ),
            'required'             => array('categoryId'),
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
                'category'      => array(
                    'type'       => 'object',
                    'properties' => array(
                        'id'       => array('type' => 'integer'),
                        'name'     => array('type' => 'string'),
                        'status'   => array('type' => 'string'),
                        'position' => array('type' => 'integer'),
                        'color'    => array('type' => array('string', 'null')),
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
        $categoryId = isset($input['categoryId']) ? McpDataHelper::toInt($input['categoryId']) : 0;
        if ($categoryId <= 0) {
            return new WP_Error(
                'amelia_invalid_category',
                __('Valid categoryId (>0) is required.', 'ameliabooking'),
                array('status' => 400)
            );
        }

        $container = McpApplicationInvoker::getContainer();

        try {
            $existing = $container->get('domain.bookable.category.repository')->getById($categoryId);
            if (!$existing instanceof Category) {
                throw new NotFoundException('Category not found');
            }
        } catch (Throwable $e) {
            return new WP_Error(
                'amelia_not_found',
                sprintf(
                    /* translators: %d: category ID */
                    __('Category ID %d not found. Use amelia/list-categories to find valid IDs.', 'ameliabooking'),
                    $categoryId
                ),
                array('status' => 404)
            );
        }

        $merged = self::mergeCategoryUpdatePayload($existing->toArray(), $input);
        if ($merged instanceof WP_Error) {
            return $merged;
        }

        $data = McpApplicationInvoker::invoke(
            UpdateCategoryController::class,
            $merged['payload'],
            array('id' => $categoryId)
        );

        if ($data instanceof WP_Error) {
            return $data;
        }

        $data     = is_array($data) ? $data : array();
        $category = isset($data['category']) && is_array($data['category'])
            ? $data['category']
            : $merged['payload'];

        return array(
            'category'      => array(
                'id'       => isset($category['id']) ? McpDataHelper::toInt($category['id'], $categoryId) : $categoryId,
                'name'     => isset($category['name']) ? McpDataHelper::toString($category['name']) : '',
                'status'   => isset($category['status']) ? McpDataHelper::toString($category['status'], 'visible') : 'visible',
                'position' => isset($category['position']) ? McpDataHelper::toInt($category['position'], 1) : 1,
                'color'    => !empty($category['color']) ? McpDataHelper::toString($category['color']) : null,
            ),
            'updatedFields' => $merged['updatedFields'],
        );
    }

    public function checkPermission(): bool
    {
        return McpPermissions::canWriteCatalog();
    }

    /**
     * @param array<string, mixed> $existing
     * @param array<string, mixed> $input
     * @return array{payload: array<string, mixed>, updatedFields: array<int, string>}|WP_Error
     */
    public static function mergeCategoryUpdatePayload(array $existing, array $input)
    {
        $payload = array(
            'name'             => isset($existing['name']) ? McpDataHelper::toString($existing['name']) : '',
            'status'           => isset($existing['status']) ? McpDataHelper::toString($existing['status'], 'visible') : 'visible',
            'position'         => isset($existing['position']) ? max(1, McpDataHelper::toInt($existing['position'], 1)) : 1,
            'color'            => isset($existing['color']) ? McpDataHelper::toString($existing['color']) : '',
            'translations'     => isset($existing['translations']) ? $existing['translations'] : null,
            'pictureFullPath'  => isset($existing['pictureFullPath']) ? $existing['pictureFullPath'] : null,
            'pictureThumbPath' => isset($existing['pictureThumbPath']) ? $existing['pictureThumbPath'] : null,
        );

        $updatedFields = array();

        if (array_key_exists('name', $input)) {
            $name = sanitize_text_field(trim(McpDataHelper::toString($input['name'])));
            if ($name === '') {
                return new WP_Error(
                    'amelia_invalid_category',
                    __('Category name cannot be empty.', 'ameliabooking'),
                    array('status' => 400)
                );
            }
            $payload['name'] = $name;
            $updatedFields[] = 'name';
        }

        if (array_key_exists('status', $input)) {
            $status = McpDataHelper::toString($input['status']);
            if (!in_array($status, array('visible', 'hidden'), true)) {
                return new WP_Error(
                    'amelia_invalid_category',
                    __('status must be "visible" or "hidden".', 'ameliabooking'),
                    array('status' => 400)
                );
            }
            $payload['status'] = $status;
            $updatedFields[]   = 'status';
        }

        if (array_key_exists('position', $input)) {
            $pos = McpDataHelper::toInt($input['position']);
            if ($pos < 1) {
                return new WP_Error(
                    'amelia_invalid_category',
                    __('position must be at least 1.', 'ameliabooking'),
                    array('status' => 400)
                );
            }
            $payload['position'] = $pos;
            $updatedFields[]     = 'position';
        }

        if (array_key_exists('color', $input)) {
            $color = sanitize_text_field(trim(McpDataHelper::toString($input['color'])));
            if ($color !== '') {
                $payload['color'] = $color;
                $updatedFields[]  = 'color';
            }
        }

        if ($updatedFields === array()) {
            return new WP_Error(
                'amelia_empty_update',
                __('Provide at least one category field to update.', 'ameliabooking'),
                array('status' => 400)
            );
        }

        return array(
            'payload'       => $payload,
            'updatedFields' => $updatedFields,
        );
    }
}
