<?php

/**
 * @copyright © Melograno Ventures. All rights reserved.
 * @licence   See LICENCE.md for license details.
 */

namespace AmeliaBooking\Infrastructure\WP\ActionSubscribers\Booking\Appointment;

use AmeliaBooking\Application\Commands\CommandResult;
use AmeliaBooking\Application\Services\Booking\BookingApplicationService;
use AmeliaBooking\Domain\Common\Exceptions\InvalidArgumentException;
use AmeliaBooking\Domain\Entity\Booking\Appointment\Appointment;
use AmeliaBooking\Domain\Entity\Booking\Appointment\CustomerBooking;
use AmeliaBooking\Domain\Entity\Entities;
use AmeliaBooking\Domain\ValueObjects\BooleanValueObject;
use AmeliaBooking\Infrastructure\Common\Container;
use AmeliaBooking\Infrastructure\Common\Exceptions\NotFoundException;
use AmeliaBooking\Infrastructure\Common\Exceptions\QueryExecutionException;
use AmeliaBooking\Infrastructure\Repository\Booking\Appointment\AppointmentRepository;
use AmeliaBooking\Infrastructure\WP\ActionSubscribers\AbstractActionSubscriber;
use AmeliaBooking\Infrastructure\WP\EventListeners\Booking\Appointment\AppointmentAddedEventHandler;
use Throwable;

/**
 * Queues appointment side effects after the booking transaction has committed.
 *
 * Class AppointmentAddedActionSubscriber
 *
 * @package AmeliaBooking\Infrastructure\WP\ActionSubscribers\Booking\Appointment
 */
class AppointmentAddedActionSubscriber extends AbstractActionSubscriber
{
    private const STAGE_BEFORE_NOTIFY = 'beforeNotify';

    /**
     * @return string
     */
    protected static function hook(): string
    {
        return 'amelia_process_appointment_added';
    }

    /**
     * @return string
     */
    protected static function logMessage(): string
    {
        return 'Amelia appointment added actions failed';
    }

    /**
     * @param array     $payload
     * @param Throwable $exception
     *
     * @return array
     */
    protected static function logContext(array $payload, Throwable $exception): array
    {
        return [
            'appointmentId' => isset($payload['appointmentId']) ? (int)$payload['appointmentId'] : 0,
            'exception'     => $exception->getMessage(),
        ];
    }

    /**
     * @param array $data
     *
     * @return bool
     */
    protected static function shouldEnqueue(array $data): bool
    {
        return !empty($data[Entities::APPOINTMENT]['id']);
    }

    /**
     * @param array $data
     *
     * @return array
     */
    protected static function payload(array $data): array
    {
        $appointment = $data[Entities::APPOINTMENT];
        $recurring = [];

        foreach ($data['recurring'] ?? [] as $recurringData) {
            if (empty($recurringData[Entities::APPOINTMENT]['id'])) {
                continue;
            }

            $recurringAppointment = $recurringData[Entities::APPOINTMENT];

            $recurring[] = [
                'id'              => (int)$recurringAppointment['id'],
                'isChangedStatus' => !empty($recurringAppointment['isChangedStatus']),
                'bookings'        => self::bookingFlags($recurringAppointment['bookings'] ?? []),
            ];
        }

        return [
            'appointmentId'   => (int)$appointment['id'],
            'isCart'          => !empty($data['isCart']),
            'isChangedStatus' => !empty($appointment['isChangedStatus']),
            'bookings'        => self::bookingFlags($appointment['bookings'] ?? []),
            'recurring'       => $recurring,
        ];
    }

    /**
     * @param Container $container
     * @param array     $payload
     *
     * @return CommandResult
     * @throws InvalidArgumentException
     * @throws NotFoundException
     * @throws QueryExecutionException
     */
    protected static function buildResult(Container $container, array $payload): CommandResult
    {
        $appointment = self::loadAppointment(
            $container,
            (int)$payload['appointmentId'],
            $payload
        );

        $recurring = [];

        foreach ($payload['recurring'] ?? [] as $recurringPayload) {
            $recurring[] = [
                Entities::APPOINTMENT => self::loadAppointment(
                    $container,
                    (int)$recurringPayload['id'],
                    $recurringPayload
                ),
            ];
        }

        $result = new CommandResult();
        $result->setResult(CommandResult::RESULT_SUCCESS);
        $result->setData(
            [
                Entities::APPOINTMENT => $appointment,
                'recurring'           => $recurring,
                'isCart'              => !empty($payload['isCart']),
            ]
        );

        return $result;
    }

    /**
     * @param CommandResult $result
     * @param Container     $container
     * @param string[]      $completedStages
     * @param callable      $stageDone
     *
     * @return void
     */
    protected static function execute(
        CommandResult $result,
        Container $container,
        array $completedStages,
        callable $stageDone
    ): void {
        if (!in_array(self::STAGE_BEFORE_NOTIFY, $completedStages, true)) {
            do_action('AmeliaAppointmentAddedBeforeNotify', $result->getData(), $container);

            $stageDone(self::STAGE_BEFORE_NOTIFY);
        }

        AppointmentAddedEventHandler::handle($result, $container, $completedStages, $stageDone);
    }

    /**
     * @param array $bookings
     *
     * @return array
     */
    private static function bookingFlags(array $bookings): array
    {
        $flags = [];

        foreach ($bookings as $booking) {
            if (empty($booking['id'])) {
                continue;
            }

            $flags[(int)$booking['id']] = [
                'isNew'           => !empty($booking['isNew']),
                'isChangedStatus' => !empty($booking['isChangedStatus']),
                'isUpdated'       => !empty($booking['isUpdated']),
            ];
        }

        return $flags;
    }

    /**
     * @param Container $container
     * @param int       $appointmentId
     * @param array     $flags
     *
     * @return array
     * @throws InvalidArgumentException
     * @throws NotFoundException
     * @throws QueryExecutionException
     */
    private static function loadAppointment(Container $container, int $appointmentId, array $flags): array
    {
        /** @var AppointmentRepository $appointmentRepository */
        $appointmentRepository = $container->get('domain.booking.appointment.repository');

        /** @var Appointment $appointment */
        $appointment = $appointmentRepository->getById(
            $appointmentId,
            [
                'skipServices'  => true,
                'skipProviders' => true,
                'skipLocations' => true,
                'skipCustomers' => true,
            ]
        );

        self::applyFlags($appointment, $flags);

        /** @var BookingApplicationService $bookingApplicationService */
        $bookingApplicationService = $container->get('application.booking.booking.service');

        $bookingApplicationService->setAppointmentEntities($appointment);

        return $appointment->toArray();
    }

    /**
     * @param Appointment $appointment
     * @param array       $flags
     *
     * @return void
     */
    private static function applyFlags(Appointment $appointment, array $flags): void
    {
        $appointment->setChangedStatus(new BooleanValueObject(!empty($flags['isChangedStatus'])));

        $bookingFlags = $flags['bookings'] ?? [];

        /** @var CustomerBooking $booking */
        foreach ($appointment->getBookings()->getItems() as $booking) {
            if ($booking->getId() === null || !isset($bookingFlags[$booking->getId()->getValue()])) {
                continue;
            }

            $flag = $bookingFlags[$booking->getId()->getValue()];

            $booking->setNew(new BooleanValueObject(!empty($flag['isNew'])));
            $booking->setChangedStatus(new BooleanValueObject(!empty($flag['isChangedStatus'])));
            $booking->setUpdated(new BooleanValueObject(!empty($flag['isUpdated'])));
        }
    }
}
