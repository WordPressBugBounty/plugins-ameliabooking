<?php

namespace AmeliaBooking\Application\Controller\Mobile\Calendar;

use AmeliaBooking\Application\Commands\Calendar\GetCalendarEventsCommand;
use AmeliaVendor\Psr\Http\Message\ServerRequestInterface as Request;

class GetCalendarEventsMobileController extends AbstractCalendarMobileController
{
    /**
     * @param array<string, mixed> $args
     */
    protected function instantiateCommand(Request $request, $args): GetCalendarEventsCommand
    {
        $command = new GetCalendarEventsCommand($args);

        $command->setField('queryParams', $this->getCalendarQueryParams($request));

        return $command;
    }
}
