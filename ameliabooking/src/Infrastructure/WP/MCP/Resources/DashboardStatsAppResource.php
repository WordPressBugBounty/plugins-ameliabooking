<?php

/**
 * @copyright © Melograno Ventures. All rights reserved.
 * @licence   See LICENCE.md for license details.
 */

declare(strict_types=1);

namespace AmeliaBooking\Infrastructure\WP\MCP\Resources;

use AmeliaBooking\Infrastructure\WP\MCP\Support\McpPermissions;

class DashboardStatsAppResource extends AbstractAmeliaAppResource
{
    public const URI = 'ui://amelia/dashboard-stats';

    public const HTML_FILE = 'dashboard-stats.html';

    public const INVOKING_STATUS = 'Loading performance report…';

    public const INVOKED_STATUS = 'Performance report ready';

    public function getName(): string
    {
        return 'amelia/dashboard-stats-app';
    }

    protected function getHtmlFileName(): string
    {
        return self::HTML_FILE;
    }

    protected function getLabel(): string
    {
        return __('Amelia Dashboard Stats UI', 'ameliabooking');
    }

    protected function getDescription(): string
    {
        return __(
            'Interactive MCP App UI for viewing Amelia revenue, booking counts, occupancy, previous-period deltas, and top services and employees.',
            'ameliabooking'
        );
    }

    public function checkPermission(): bool
    {
        return McpPermissions::canReadDashboard();
    }
}
