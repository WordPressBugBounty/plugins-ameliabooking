<?php

/**
 * @copyright © Melograno Ventures. All rights reserved.
 * @licence   See LICENCE.md for license details.
 */

declare(strict_types=1);

namespace AmeliaBooking\Infrastructure\WP\MCP\Abilities;

use WP_Error;

interface AmeliaAbilityInterface
{
    /**
     * Unique WordPress ability identifier (e.g. 'amelia/list-services').
     *
     * @return string
     */
    public function getName(): string;

    /**
     * Build the WordPress Abilities API registration array.
     *
     * @return array<string, mixed>
     */
    public function getDefinition(): array;

    /**
     * Execute the ability with normalized input parameters.
     *
     * @param array<string, mixed> $input
     * @return mixed|WP_Error
     */
    public function execute(array $input);

    /**
     * Check whether the current user can execute this ability.
     *
     * @return bool
     */
    public function checkPermission(): bool;
}
