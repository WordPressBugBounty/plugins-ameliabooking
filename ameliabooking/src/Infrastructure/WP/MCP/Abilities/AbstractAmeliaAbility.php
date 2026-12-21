<?php

/**
 * @copyright © Melograno Ventures. All rights reserved.
 * @licence   See LICENCE.md for license details.
 */

declare(strict_types=1);

namespace AmeliaBooking\Infrastructure\WP\MCP\Abilities;

use AmeliaBooking\Infrastructure\WP\MCP\Support\McpDataHelper;

abstract class AbstractAmeliaAbility implements AmeliaAbilityInterface
{
    public const CATEGORY_READ = 'amelia-read';

    public const CATEGORY_WRITE = 'amelia-write';

    abstract protected function getLabel(): string;

    abstract protected function getDescription(): string;

    abstract protected function getCategory(): string;

    /**
     * @return array<string, mixed>
     */
    abstract protected function getInputSchema(): array;

    /**
     * @return array<string, mixed>
     */
    abstract protected function getOutputSchema(): array;

    protected function isReadOnly(): bool
    {
        return $this->getCategory() === self::CATEGORY_READ;
    }

    protected function isDestructive(): bool
    {
        return false;
    }

    protected function isIdempotent(): bool
    {
        return false;
    }

    /**
     * @return array<string, mixed>
     */
    protected function getAnnotations(): array
    {
        if ($this->isReadOnly()) {
            return array(
                'title'         => $this->getLabel(),
                'readonly'      => true,
                'destructive'   => false,
                'idempotent'    => true,
                'openWorldHint' => false,
            );
        }

        return array(
            'title'         => $this->getLabel(),
            'readonly'      => false,
            'destructive'   => $this->isDestructive(),
            'idempotent'    => $this->isIdempotent(),
            'openWorldHint' => false,
        );
    }

    /**
     * @return array<string, mixed>
     */
    protected function getMcpMeta(): array
    {
        return array('public' => true);
    }

    /**
     * @return array<string, mixed>
     */
    public function getDefinition(): array
    {
        return array(
            'label'               => $this->getLabel(),
            'description'         => $this->getDescription(),
            'category'            => $this->getCategory(),
            'input_schema'        => $this->getInputSchema(),
            'output_schema'       => $this->getOutputSchema(),
            'execute_callback'    => function ($input = array()) {
                $normalized = is_array($input) ? $input : array();

                if ($this->isReadOnly()) {
                    return McpDataHelper::runReadCallback(function () use ($normalized) {
                        return $this->execute($normalized);
                    });
                }

                return $this->execute($normalized);
            },
            'permission_callback' => function () {
                return $this->checkPermission();
            },
            'meta'                => array(
                'annotations'  => $this->getAnnotations(),
                'show_in_rest' => true,
                'mcp'          => $this->getMcpMeta(),
            ),
        );
    }
}
