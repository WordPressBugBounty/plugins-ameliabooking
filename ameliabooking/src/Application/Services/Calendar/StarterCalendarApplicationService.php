<?php

namespace AmeliaBooking\Application\Services\Calendar;

/**
 * Class StarterCalendarApplicationService
 *
 * @package AmeliaBooking\Application\Services\Calendar
 */
class StarterCalendarApplicationService extends AbstractCalendarApplicationService
{
    /**
     * @param object      $entity
     * @param string|null $title
     * @param string|null $description
     *
     * @return array
     */
    public function getCalendarEventData($entity, $title, $description): array
    {
        return [
            'title'       => '',
            'description' => '',
        ];
    }
}
