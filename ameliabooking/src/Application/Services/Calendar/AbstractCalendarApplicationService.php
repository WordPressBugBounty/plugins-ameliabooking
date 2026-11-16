<?php

namespace AmeliaBooking\Application\Services\Calendar;

use AmeliaBooking\Domain\Common\Exceptions\InvalidArgumentException;
use AmeliaBooking\Domain\Entity\Booking\Appointment\Appointment;
use AmeliaBooking\Domain\Entity\Booking\Event\Event;
use AmeliaBooking\Infrastructure\Common\Container;
use AmeliaBooking\Infrastructure\Common\Exceptions\NotFoundException;
use AmeliaBooking\Infrastructure\Common\Exceptions\QueryExecutionException;
use Exception;
use Interop\Container\Exception\ContainerException;

/**
 * Class AbstractCalendarApplicationService
 *
 * @package AmeliaBooking\Application\Services\Calendar
 */
abstract class AbstractCalendarApplicationService
{
    protected $container;

    /**
     * AbstractCalendarApplicationService constructor.
     *
     * @param Container $container
     */
    public function __construct(Container $container)
    {
        $this->container = $container;
    }

    /**
     * @param Appointment|Event $entity
     * @param string|null       $title
     * @param string|null       $description
     *
     * @return array
     *
     * @throws InvalidArgumentException
     * @throws NotFoundException
     * @throws QueryExecutionException
     * @throws ContainerException
     * @throws Exception
     */
    abstract public function getCalendarEventData($entity, $title, $description): array;
}
