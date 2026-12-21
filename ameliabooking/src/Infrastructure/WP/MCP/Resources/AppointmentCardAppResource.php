<?php

/**
 * @copyright © Melograno Ventures. All rights reserved.
 * @licence   See LICENCE.md for license details.
 */

declare(strict_types=1);

namespace AmeliaBooking\Infrastructure\WP\MCP\Resources;

use AmeliaBooking\Infrastructure\WP\MCP\Support\McpPermissions;

class AppointmentCardAppResource extends AbstractAmeliaAppResource
{
    public const URI = 'ui://amelia/appointment-card';

    public const HTML_FILE = 'appointment-card.html';

    public const INVOKING_STATUS = 'Opening appointment…';

    public const INVOKED_STATUS = 'Appointment ready';

    public function getName(): string
    {
        return 'amelia/appointment-card-app';
    }

    protected function getHtmlFileName(): string
    {
        return self::HTML_FILE;
    }

    protected function getLabel(): string
    {
        return __('Amelia Appointment Card UI', 'ameliabooking');
    }

    protected function getDescription(): string
    {
        return __(
            'Interactive MCP App UI card for inspecting, approving, rescheduling, and canceling a single Amelia appointment.',
            'ameliabooking'
        );
    }

    public function checkPermission(): bool
    {
        return McpPermissions::canReadAppointments();
    }
}
