<?php

namespace AmeliaBooking\Application\Controller\Booking\Appointment;

use AmeliaBooking\Application\Commands\Booking\Appointment\CancelBookingCommand;
use AmeliaBooking\Application\Commands\CommandResult;
use AmeliaBooking\Application\Controller\Controller;
use AmeliaBooking\Domain\Entity\User\AbstractUser;
use AmeliaBooking\Domain\Events\DomainEventBus;
use AmeliaVendor\Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Class CancelBookingController
 *
 * @package AmeliaBooking\Application\Controller\Booking\Appointment
 */
class CancelBookingController extends Controller
{
    /**
     * Fields for cancel booking that can be received from front-end
     *
     * @var array
     */
    protected $allowedFields = [
        'type',
    ];

    /**
     * Instantiates the Update Appointment command to hand it over to the Command Handler
     *
     * @param Request $request
     * @param         $args
     *
     * @return CancelBookingCommand
     * @throws \RuntimeException
     */
    protected function instantiateCommand(Request $request, $args)
    {
        $command     = new CancelBookingCommand($args);
        $requestBody = $request->getParsedBody();

        $this->setCommandFields($command, $requestBody);
        $command->setToken($request);

        $params = (array)$request->getQueryParams();

        if (isset($params['source'])) {
            $command->setPage($params['source']);
        }

        return $command;
    }

    /**
     * The command result carries the whole reservation, with every attendee's booking, because the
     * BookingCanceled listeners (notifications, calendars, web hooks) need it. A customer, or a caller that is
     * not logged in, gets back only the outcome of the cancel, none of the reservation.
     *
     * No native return type: the parent returns the data as given, which is not always an array,
     * and PHP 7.4 cannot declare that.
     *
     * @param CancelBookingCommand $command
     * @param mixed                $data
     *
     * @return mixed
     */
    protected function removeProviderSensitiveData($command, $data)
    {
        $data = parent::removeProviderSensitiveData($command, $data);

        if (!is_array($data)) {
            return $data;
        }

        $currentUser = $command->getAuthorizedUser() ?: $this->permissionsService->getCurrentUser();

        if ($currentUser !== null && $currentUser->getType() !== AbstractUser::USER_ROLE_CUSTOMER) {
            return $data;
        }

        // A refused cancel carries only this flag, there is nothing to hide.
        if (isset($data['cancelBookingUnavailable'])) {
            return ['cancelBookingUnavailable' => $data['cancelBookingUnavailable']];
        }

        // The cabinet only needs to know the cancel went through.
        return [
            'type'    => $data['type'] ?? null,
            'status'  => $data['status'] ?? null,
            'message' => $data['message'] ?? null,
        ];
    }

    /**
     * @param DomainEventBus $eventBus
     * @param CommandResult  $result
     *
     * @return void
     */
    protected function emitSuccessEvent(DomainEventBus $eventBus, CommandResult $result)
    {
        $eventBus->emit('BookingCanceled', $result);
    }
}
