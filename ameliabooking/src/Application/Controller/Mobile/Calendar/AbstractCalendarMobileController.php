<?php

namespace AmeliaBooking\Application\Controller\Mobile\Calendar;

use AmeliaBooking\Application\Controller\Mobile\MobileV1Controller;
use AmeliaVendor\Psr\Http\Message\ServerRequestInterface as Request;

abstract class AbstractCalendarMobileController extends MobileV1Controller
{
    /**
     * @return array<string, mixed>
     */
    protected function getCalendarQueryParams(Request $request): array
    {
        $params = (array)$request->getQueryParams();

        $this->setArrayParams($params, ['entitiesToShow']);

        $entitiesToShow = isset($params['entitiesToShow'])
            ? array_values(array_intersect(['appointments', 'events'], $this->getStrings($params['entitiesToShow'])))
            : ['appointments', 'events'];

        return [
            'view'              => 'timeGridWeek',
            'calendarStartDate' => $this->getString($params, 'calendarStartDate'),
            'calendarEndDate'   => $this->getString($params, 'calendarEndDate'),
            'entitiesToShow'    => $entitiesToShow,
            'statuses'          => in_array('pendingAppointments', $this->getStrings($params['statuses'] ?? []), true)
                ? ['pendingAppointments']
                : [],
            'services'          => $this->getIds($params['services'] ?? []),
            'locations'         => $this->getIds($params['locations'] ?? []),
            'events'            => $this->getIds($params['events'] ?? []),
            'providers'         => $this->getIds($params['providers'] ?? []),
        ];
    }

    /**
     * @param array<string, mixed> $params
     */
    private function getString(array $params, string $key): string
    {
        return isset($params[$key]) && is_string($params[$key]) ? trim($params[$key]) : '';
    }

    /**
     * @param mixed $values
     *
     * @return string[]
     */
    private function getStrings($values): array
    {
        return array_values(array_filter((array)$values, 'is_string'));
    }

    /**
     * @param mixed $values
     *
     * @return int[]
     */
    private function getIds($values): array
    {
        return array_values(
            array_unique(
                array_filter(
                    array_map('intval', array_filter((array)$values, 'is_scalar')),
                    function ($id) {
                        return $id > 0;
                    }
                )
            )
        );
    }
}
