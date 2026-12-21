<?php

/**
 * @copyright © Melograno Ventures. All rights reserved.
 * @licence   See LICENCE.md for license details.
 */

declare(strict_types=1);

namespace AmeliaBooking\Infrastructure\WP\MCP\Resources;

use AmeliaBooking\Infrastructure\WP\MCP\Support\McpPermissions;

class AvailabilityPickerAppResource extends AbstractAmeliaAppResource
{
    public const URI = 'ui://amelia/availability-picker';

    public const HTML_FILE = 'availability-picker.html';

    public const INVOKING_STATUS = 'Checking available slots…';

    public const INVOKED_STATUS = 'Available slots ready';

    public function getName(): string
    {
        return 'amelia/availability-picker-app';
    }

    protected function getHtmlFileName(): string
    {
        return self::HTML_FILE;
    }

    protected function getLabel(): string
    {
        return __('Amelia Availability Picker UI', 'ameliabooking');
    }

    protected function getDescription(): string
    {
        return __(
            'Interactive MCP App UI for browsing open dates and time slots returned by amelia/check-availability.',
            'ameliabooking'
        );
    }

    public function checkPermission(): bool
    {
        return McpPermissions::canCheckAvailability();
    }
}
