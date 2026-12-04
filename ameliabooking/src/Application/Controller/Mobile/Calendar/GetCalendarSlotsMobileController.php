<?php

namespace AmeliaBooking\Application\Controller\Mobile\Calendar;

use AmeliaBooking\Application\Commands\Calendar\GetCalendarSlotsCommand;
use AmeliaVendor\Psr\Http\Message\ServerRequestInterface as Request;

class GetCalendarSlotsMobileController extends AbstractCalendarMobileController
{
    /**
     * @param array<string, mixed> $args
     */
    protected function instantiateCommand(Request $request, $args): GetCalendarSlotsCommand
    {
        $command = new GetCalendarSlotsCommand($args);

        $command->setField('queryParams', $this->getCalendarQueryParams($request));

        return $command;
    }
}
