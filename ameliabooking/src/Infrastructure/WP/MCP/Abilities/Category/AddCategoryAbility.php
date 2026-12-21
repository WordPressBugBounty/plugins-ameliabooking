<?php

/**
 * @copyright © Melograno Ventures. All rights reserved.
 * @licence   See LICENCE.md for license details.
 */

declare(strict_types=1);

namespace AmeliaBooking\Infrastructure\WP\MCP\Abilities\Category;

use AmeliaBooking\Application\Controller\Bookable\Category\AddCategoryController;
use AmeliaBooking\Domain\Collection\AbstractCollection;
use AmeliaBooking\Infrastructure\WP\MCP\Abilities\AbstractAmeliaAbility;
use AmeliaBooking\Infrastructure\WP\MCP\Support\McpApplicationInvoker;
use AmeliaBooking\Infrastructure\WP\MCP\Support\McpPermissions;
use WP_Error;

class AddCategoryAbility extends AbstractAmeliaAbility
{
    public function getName(): string
    {
        return 'amelia/add-category';
    }

    protected function getLabel(): string
    {
        return __('Add Category', 'ameliabooking');
    }

    protected function getDescription(): string
    {
        return __(
            'Use when the user wants to add or create a new service category.' .
            ' ALWAYS confirm the category name with the user before calling this ability.' .
            ' Returns the created category with its assigned ID for use in amelia/add-service.',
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
                // Blank strings are validated in execute() so callers receive "Category name is required."
                // rather than a generic JSON Schema validation error.
                'name'     => array(
                    'type'        => 'string',
                    'maxLength'   => 255,
                    'description' => 'Category name (required, up to 255 characters). Confirm with the user before submitting.',
                ),
                'color'    => array(
                    'type'        => 'string',
                    'description' => 'Category color as a hex value (e.g. "#1788FB"). Default: #1788FB',
                ),
                'status'   => array(
                    'type'        => 'string',
                    'enum'        => array('visible', 'hidden'),
                    'description' => 'Visibility status ("visible" or "hidden"). Default: "visible"',
                ),
                'position' => array(
                    'type'        => 'integer',
                    'minimum'     => 1,
                    'description' => 'Display order position (optional). Defaults to the end of the category list.',
                ),
            ),
            'required'             => array('name'),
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
                'category' => array(
                    'type'        => 'object',
                    'description' => 'The newly created category',
                    'properties'  => array(
                        'id'       => array('type' => 'integer', 'description' => 'Assigned category ID'),
                        'name'     => array('type' => 'string'),
                        'status'   => array('type' => 'string'),
                        'position' => array('type' => 'integer'),
                        'color'    => array('type' => array('string', 'null')),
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
        $name = isset($input['name']) ? sanitize_text_field(trim((string) $input['name'])) : '';
        if ($name === '') {
            return new WP_Error(
                'amelia_invalid_request',
                __('Category name is required.', 'ameliabooking'),
                array('status' => 400)
            );
        }

        $position = !empty($input['position']) ? max(1, (int) $input['position']) : self::resolveNextPosition();
        $status   = !empty($input['status']) && in_array($input['status'], array('visible', 'hidden'), true)
            ? (string) $input['status']
            : 'visible';
        $color    = !empty($input['color']) ? sanitize_text_field((string) $input['color']) : '#1788FB';

        $data = McpApplicationInvoker::invoke(
            AddCategoryController::class,
            array(
                'name'     => $name,
                'status'   => $status,
                'position' => $position,
                'color'    => $color,
            )
        );

        if ($data instanceof WP_Error) {
            return $data;
        }

        $data     = is_array($data) ? $data : array();
        $category = isset($data['category']) && is_array($data['category']) ? $data['category'] : array();

        return array(
            'category' => array(
                'id'       => isset($category['id']) ? (int) $category['id'] : 0,
                'name'     => isset($category['name']) ? (string) $category['name'] : '',
                'status'   => isset($category['status']) ? (string) $category['status'] : $status,
                'position' => isset($category['position']) ? (int) $category['position'] : $position,
                'color'    => !empty($category['color']) ? (string) $category['color'] : $color,
            ),
        );
    }

    public function checkPermission(): bool
    {
        return McpPermissions::canWriteCatalog();
    }

    private static function resolveNextPosition(): int
    {
        $categories = McpApplicationInvoker::getContainer()
            ->get('domain.bookable.category.repository')
            ->getAllIndexedById();

        if (!$categories instanceof AbstractCollection) {
            return 1;
        }

        $maxPosition = 0;
        foreach ($categories->toArray() as $category) {
            if (is_array($category) && isset($category['position'])) {
                $maxPosition = max($maxPosition, (int) $category['position']);
            }
        }

        return $maxPosition + 1;
    }
}
