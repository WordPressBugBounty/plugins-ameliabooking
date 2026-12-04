<?php

namespace AmeliaBooking\Application\Controller\Mobile\Appointments;

use AmeliaBooking\Application\Commands\Mobile\Appointments\GetAppointmentOptionsCommand;
use AmeliaBooking\Application\Controller\Mobile\MobileV1Controller;
use AmeliaVendor\Psr\Http\Message\ServerRequestInterface as Request;

class GetAppointmentOptionsMobileController extends MobileV1Controller
{
    /**
     * @param array<string, mixed> $args
     */
    protected function instantiateCommand(Request $request, $args): GetAppointmentOptionsCommand
    {
        $command = new GetAppointmentOptionsCommand($args);

        $params = (array)$request->getQueryParams();

        $command->setField(
            'params',
            array_intersect_key($params, array_flip(['field', 'categoryId', 'serviceId', 'employeeId']))
        );

        return $command;
    }
}
