<?php

/**
 * @copyright © Melograno Ventures. All rights reserved.
 * @licence   See LICENCE.md for license details.
 */

declare(strict_types=1);

namespace AmeliaBooking\Infrastructure\WP\MCP\Resources;

use AmeliaBooking\Infrastructure\WP\MCP\Support\McpPermissions;

class AppointmentsAgendaAppResource extends AbstractAmeliaAppResource
{
    public const URI = 'ui://amelia/appointments-agenda';

    public const HTML_FILE = 'appointments-agenda.html';

    public const INVOKING_STATUS = 'Loading appointments…';

    public const INVOKED_STATUS = 'Appointments loaded';

    public function getName(): string
    {
        return 'amelia/appointments-agenda-app';
    }

    protected function getHtmlFileName(): string
    {
        return self::HTML_FILE;
    }

    protected function getLabel(): string
    {
        return __('Amelia Appointments Agenda UI', 'ameliabooking');
    }

    protected function getDescription(): string
    {
        return __(
            'Interactive MCP App UI for viewing, filtering, approving, canceling, and rescheduling Amelia appointments.',
            'ameliabooking'
        );
    }

    public function checkPermission(): bool
    {
        return McpPermissions::canReadAppointments();
    }
}
