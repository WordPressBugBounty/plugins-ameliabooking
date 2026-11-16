<?php

/**
 * @copyright © Melograno Ventures. All rights reserved.
 * @licence   See LICENCE.md for license details.
 */

namespace AmeliaBooking\Infrastructure\WP\EventListeners\Booking\Event;

use AmeliaBooking\Application\Commands\CommandResult;
use AmeliaBooking\Application\Services\Notification\ApplicationNotificationService;
use AmeliaBooking\Application\Services\Integration\ApplicationIntegrationService;
use AmeliaBooking\Application\Services\Mobile\PushNotificationService;
use AmeliaBooking\Domain\Services\Mobile\MobileNotificationPreferences;
use AmeliaBooking\Application\Services\WebHook\AbstractWebHookApplicationService;
use AmeliaBooking\Domain\Common\Exceptions\InvalidArgumentException;
use AmeliaBooking\Domain\Entity\Entities;
use AmeliaBooking\Domain\Entity\Booking\Appointment\CustomerBooking;
use AmeliaBooking\Domain\Entity\Booking\Event\Event;
use AmeliaBooking\Domain\Factory\Booking\Appointment\CustomerBookingFactory;
use AmeliaBooking\Domain\Factory\Booking\Event\EventFactory;
use AmeliaBooking\Domain\Collection\Collection;
use AmeliaBooking\Infrastructure\Common\Container;
use AmeliaBooking\Infrastructure\Common\Exceptions\NotFoundException;
use AmeliaBooking\Infrastructure\Common\Exceptions\QueryExecutionException;
use Exception;

/**
 * Class BookingCanceledEventHandler
 *
 * @package AmeliaBooking\Infrastructure\WP\EventListeners\Booking\Event
 */
class BookingCanceledEventHandler
{
    /** @var string */
    public const BOOKING_CANCELED = 'bookingCanceled';

    /**
     * @param CommandResult $commandResult
     * @param Container     $container
     *
     * @throws NotFoundException
     * @throws InvalidArgumentException
     * @throws QueryExecutionException
     * @throws Exception
     */
    public static function handle($commandResult, $container): void
    {
        /** @var ApplicationNotificationService $applicationNotificationService */
        $applicationNotificationService = $container->get('application.notification.service');
        /** @var ApplicationIntegrationService $applicationIntegrationService */
        $applicationIntegrationService = $container->get('application.integration.service');
        /** @var PushNotificationService $pushNotificationService */
        $pushNotificationService = $container->get('application.mobile.pushNotification.service');
        /** @var AbstractWebHookApplicationService $webHookService */
        $webHookService = $container->get('application.webHook.service');

        $eventArray = $commandResult->getData()[Entities::EVENT];

        /** @var Event $event */
        $event = EventFactory::create($eventArray);

        $applicationIntegrationService->handleEvent(
            $event,
            $event->getPeriods(),
            $eventArray,
            ApplicationIntegrationService::BOOKING_CANCELED,
            [
                ApplicationIntegrationService::SKIP_ZOOM_MEETING => true,
                ApplicationIntegrationService::SKIP_LESSON_SPACE => true,
            ]
        );

        $bookingArray = $commandResult->getData()[Entities::BOOKING];

        /** @var CustomerBooking $booking */
        $booking = CustomerBookingFactory::create($bookingArray);

        $eventArray['bookings'] = [$bookingArray];

        /** @var Collection $bookings */
        $bookings = new Collection();

        $bookings->addItem($booking);

        $event->setBookings($bookings);

        $applicationNotificationService->sendEventCustomersStatusNotifications(
            $event,
            $booking
        );

        $applicationNotificationService->sendProviderEventBookingCancelledNotifications(
            $event,
            $booking,
        );

        $pushNotificationService->sendFromArray(
            $eventArray,
            MobileNotificationPreferences::CATEGORY_CHANGES,
            $booking->toArray()
        );

        $webHookService->process(self::BOOKING_CANCELED, $eventArray, [$bookingArray]);
    }
}
