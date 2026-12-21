<?php

/**
 * @copyright © Melograno Ventures. All rights reserved.
 * @licence   See LICENCE.md for license details.
 */

declare(strict_types=1);

namespace AmeliaBooking\Infrastructure\WP\MCP\Resources;

use AmeliaBooking\Infrastructure\WP\MCP\Support\McpPermissions;

class CustomerPreviewAppResource extends AbstractAmeliaAppResource
{
    public const URI = 'ui://amelia/customer-preview';

    public const HTML_FILE = 'customer-preview.html';

    public const INVOKING_STATUS = 'Loading customers…';

    public const INVOKED_STATUS = 'Customers ready';

    public function getName(): string
    {
        return 'amelia/customer-preview-app';
    }

    protected function getHtmlFileName(): string
    {
        return self::HTML_FILE;
    }

    protected function getLabel(): string
    {
        return __('Amelia Customer Preview UI', 'ameliabooking');
    }

    protected function getDescription(): string
    {
        return __(
            'Interactive MCP App UI for previewing, filtering, and selecting Amelia customers.',
            'ameliabooking'
        );
    }

    public function checkPermission(): bool
    {
        return McpPermissions::canListCustomers();
    }
}
