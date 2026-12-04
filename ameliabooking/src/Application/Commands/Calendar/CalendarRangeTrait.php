<?php

/**
 * @copyright © Melograno Ventures. All rights reserved.
 * @licence   See LICENCE.md for license details.
 */

namespace AmeliaBooking\Application\Commands\Calendar;

use AmeliaBooking\Application\Services\Helper\HelperService;
use AmeliaBooking\Domain\Services\DateTime\DateTimeService;
use DateTime;

trait CalendarRangeTrait
{
    /**
     * @param array<string, mixed> $queryParams
     *
     * @return string[]|null
     */
    private function getCalendarRange(array $queryParams, string $timeZone): ?array
    {
        $startDate = $queryParams['calendarStartDate'] ?? null;
        $endDate   = $queryParams['calendarEndDate'] ?? null;

        if (!is_string($startDate) || !is_string($endDate) || !DateTimeService::isValidDateRange($startDate, $endDate, 62)) {
            return null;
        }

        $range = [
            'dates'    => [$startDate, (new DateTime($endDate))->modify('-1 day')->format('Y-m-d')],
            'timeZone' => $timeZone,
        ];

        /** @var HelperService $helperService */
        $helperService = $this->container->get('application.helper.service');

        $helperService->convertDates($range);

        return $range['dates'];
    }
}
