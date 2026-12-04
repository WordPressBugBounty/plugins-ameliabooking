<?php

namespace AmeliaBooking\Application\Controller\Mobile\TimeSlots;

use AmeliaBooking\Application\Commands\Booking\Appointment\GetTimeSlotsCommand;
use AmeliaBooking\Application\Controller\Mobile\MobileV1Controller;
use AmeliaBooking\Domain\Entity\Entities;
use AmeliaVendor\Psr\Http\Message\ServerRequestInterface as Request;

class GetTimeSlotsMobileController extends MobileV1Controller
{
    /**
     * @param array<string, mixed> $args
     */
    protected function instantiateCommand(Request $request, $args): GetTimeSlotsCommand
    {
        $command = new GetTimeSlotsCommand($args);

        $params = (array)$request->getQueryParams();

        $timeZone = !empty($params['timeZone']) && is_string($params['timeZone']) ? $params['timeZone'] : '';

        $command->setField('serviceId', !empty($params['serviceId']) ? (int)$params['serviceId'] : 0);
        $command->setField('providerIds', !empty($params['providerId']) ? [(int)$params['providerId']] : []);
        $command->setField('locationId', !empty($params['locationId']) ? (int)$params['locationId'] : 0);
        $command->setField('locationIds', []);
        $command->setField('serviceDuration', 0);
        $command->setField('weekDays', [1, 2, 3, 4, 5, 6, 7]);
        $command->setField(
            'startDateTime',
            !empty($params['startDateTime']) && is_string($params['startDateTime']) ? $params['startDateTime'] : ''
        );
        $command->setField(
            'endDateTime',
            !empty($params['endDateTime']) && is_string($params['endDateTime']) ? $params['endDateTime'] : ''
        );
        $command->setField('extras', $this->getExtras($params['extras'] ?? null));
        $command->setField('prebooked', []);
        $command->setField(
            'excludeAppointmentId',
            !empty($params['excludeAppointmentId']) ? (int)$params['excludeAppointmentId'] : 0
        );
        $command->setField('persons', !empty($params['persons']) ? max(1, (int)$params['persons']) : 1);
        $command->setField('group', 1);
        $command->setField('page', Entities::APPOINTMENTS);
        $command->setField('monthsLoad', !empty($params['monthsLoad']) ? max(0, (int)$params['monthsLoad']) : 0);
        $command->setField('queryTimeZone', $timeZone);
        $command->setField('timeZone', $timeZone);
        $command->setField('structured', null);

        return $command;
    }

    /**
     * @param mixed $extras
     *
     * @return array<int, array<string, int>>
     */
    private function getExtras($extras): array
    {
        $extras = is_string($extras) ? json_decode(stripslashes($extras), true) : null;

        $selectedExtras = [];

        foreach (is_array($extras) ? $extras : [] as $extra) {
            if (is_array($extra) && !empty($extra['id'])) {
                $selectedExtras[] = [
                    'id'       => (int)$extra['id'],
                    'quantity' => !empty($extra['quantity']) ? max(1, (int)$extra['quantity']) : 1,
                ];
            }
        }

        return $selectedExtras;
    }
}
