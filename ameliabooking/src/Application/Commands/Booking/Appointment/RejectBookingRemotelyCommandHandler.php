<?php

namespace AmeliaBooking\Application\Commands\Booking\Appointment;

use AmeliaBooking\Application\Commands\CommandHandler;
use AmeliaBooking\Application\Commands\CommandResult;
use AmeliaBooking\Application\Common\Exceptions\AccessDeniedException;
use AmeliaBooking\Application\Services\Booking\BookingFallbackService;
use AmeliaBooking\Application\Services\Helper\HelperService;
use AmeliaBooking\Domain\Common\Exceptions\BookingCancellationException;
use AmeliaBooking\Domain\Entity\Booking\Appointment\CustomerBooking;
use AmeliaBooking\Domain\Entity\Entities;
use AmeliaBooking\Domain\Services\Reservation\ReservationServiceInterface;
use AmeliaBooking\Domain\Services\Settings\SettingsService;
use AmeliaBooking\Domain\ValueObjects\Number\Integer\Id;
use AmeliaBooking\Domain\Common\Exceptions\InvalidArgumentException;
use AmeliaBooking\Domain\ValueObjects\String\BookingStatus;
use AmeliaBooking\Domain\ValueObjects\String\Token;
use AmeliaBooking\Infrastructure\Common\Exceptions\NotFoundException;
use AmeliaBooking\Infrastructure\Common\Exceptions\QueryExecutionException;
use AmeliaBooking\Infrastructure\Repository\Booking\Appointment\CustomerBookingRepository;
use AmeliaBooking\Infrastructure\WP\Translations\BackendStrings;
use Slim\Exception\ContainerException;
use Slim\Exception\ContainerValueNotFoundException;
use UnexpectedValueException;

/**
 * Class RejectBookingRemotelyCommandHandler
 *
 * @package AmeliaBooking\Application\Commands\Booking\Appointment
 */
class RejectBookingRemotelyCommandHandler extends CommandHandler
{
    /**
     * @var array
     */
    public $mandatoryFields = [
        'token',
    ];

    /**
     * Statuses an employee can reject from the email link. Canceled, rejected and no-show
     * bookings are already closed, so the link must not move them.
     */
    private const REJECTABLE_STATUSES = [
        BookingStatus::PENDING,
        BookingStatus::APPROVED,
        BookingStatus::WAITING,
    ];

    /**
     * @throws UnexpectedValueException
     * @throws ContainerException
     * @throws \InvalidArgumentException
     * @throws ContainerValueNotFoundException
     * @throws QueryExecutionException
     * @throws InvalidArgumentException
     * @throws AccessDeniedException
     * @throws NotFoundException
     */
    public function handle(RejectBookingRemotelyCommand $command): CommandResult
    {
        $this->checkMandatoryFields($command);

        $result = new CommandResult();

        // The link is built for appointment bookings only, and the signature does not cover
        // a request type, so the type is not taken from the request.
        $type = Entities::APPOINTMENT;

        /** @var CustomerBookingRepository $bookingRepository */
        $bookingRepository = $this->container->get('domain.booking.customerBooking.repository');

        /** @var HelperService $helperService */
        $helperService = $this->container->get('application.helper.service');

        /** @var SettingsService $settingsService */
        $settingsService = $this->container->get('domain.settings.service');

        $notificationSettings = $settingsService->getCategorySettings('notifications');

        // Reject is the business-side decision, so only the employee link signature authorizes it.
        // The customer's booking token (cancel link, ICS) must not. Checked before the lookup, so
        // the response does not tell which booking ids exist.
        if (!$helperService->isEmployeeRejectToken((int)$command->getArg('id'), (string)$command->getField('token'))) {
            throw new AccessDeniedException('You are not allowed to update booking status');
        }

        /** @var CustomerBooking|null $booking */
        $booking = $bookingRepository->getById((int)$command->getArg('id'));

        // Event bookings have no appointment id.
        /** @var Id|null $appointmentId */
        $appointmentId = $booking !== null ? $booking->getAppointmentId() : null;

        if (
            $booking === null ||
            $appointmentId === null ||
            !in_array($booking->getStatus()->getValue(), self::REJECTABLE_STATUSES, true)
        ) {
            return $this->buildFailedResult($result, $notificationSettings);
        }

        $token = $bookingRepository->getToken((int)$command->getArg('id'));

        if (!empty($token['token'])) {
            $booking->setToken(new Token($token['token']));
        }

        /** @var ReservationServiceInterface $reservationService */
        $reservationService = $this->container->get('application.reservation.service')->get($type);

        $status = BookingStatus::REJECTED;

        do_action('amelia_before_booking_rejected_link', $booking->toArray());

        try {
            $bookingData = $reservationService->updateStatus($booking, $status);
        } catch (BookingCancellationException $e) {
            return $this->buildFailedResult($result, $notificationSettings);
        }

        $result->setResult(CommandResult::RESULT_SUCCESS);
        $result->setMessage('Successfully updated booking status');
        $result->setData(
            array_merge(
                $bookingData,
                [
                    'type'    => $type,
                    'status'  => $status,
                    'message' => BackendStrings::get('appointment_status_changed') . strtolower(BackendStrings::get($status))
                ]
            )
        );

        if ($notificationSettings['rejectSuccessUrl']) {
            $result->setUrl($notificationSettings['rejectSuccessUrl']);

            do_action('amelia_after_booking_rejected_link', $booking->toArray());

            return $result;
        }

        // No redirect URL defined - show fallback page
        return $result->setHtml(BookingFallbackService::getFallbackHtml('rejected'));
    }

    /**
     * The link was valid but the booking can't be rejected (missing, closed, or the update failed).
     *
     * @param array<string, mixed> $notificationSettings
     */
    private function buildFailedResult(CommandResult $result, array $notificationSettings): CommandResult
    {
        $result->setResult(CommandResult::RESULT_ERROR);
        $result->setMessage('Booking status can not be updated');

        if (!empty($notificationSettings['rejectErrorUrl'])) {
            $result->setUrl($notificationSettings['rejectErrorUrl']);

            return $result;
        }

        return $result->setHtml(BookingFallbackService::getFallbackHtml('failed'));
    }
}
