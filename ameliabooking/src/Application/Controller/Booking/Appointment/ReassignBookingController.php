<?php

namespace AmeliaBooking\Application\Controller\Booking\Appointment;

use AmeliaBooking\Application\Commands\Booking\Appointment\ReassignBookingCommand;
use AmeliaBooking\Application\Commands\CommandResult;
use AmeliaBooking\Application\Controller\Controller;
use AmeliaBooking\Application\Services\User\SensitiveDataService;
use AmeliaBooking\Domain\Entity\User\AbstractUser;
use AmeliaBooking\Domain\Events\DomainEventBus;
use RuntimeException;
use AmeliaVendor\Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Class ReassignBookingController
 *
 * @package AmeliaBooking\Application\Controller\Booking\Appointment
 */
class ReassignBookingController extends Controller
{
    /**
     * Fields for booking that can be received from front-end
     *
     * @var array
     */
    public $allowedFields = [
        'bookingStart',
        'utcOffset',
        'timeZone',
        'status',
        'serviceId',
        'providerId',
        'locationId',
        'notifyParticipants',
        'customFields',
        'internalNotes',
    ];

    /**
     * Instantiates the Reassign Booking command to hand it over to the Command Handler
     *
     * @param Request $request
     * @param         $args
     *
     * @return ReassignBookingCommand
     * @throws RuntimeException
     */
    protected function instantiateCommand(Request $request, $args)
    {
        $command = new ReassignBookingCommand($args);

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
     * Hides staff-only appointment fields and other customers' bookings from a customer rescheduling their own
     * booking. Applied to the serialized response only: the BookingReassigned event builds its notifications and
     * calendar updates from the same result, so it has to keep every booking of the appointments involved.
     *
     * No native return type: the parent returns the data as given, which is not always an array, and PHP 7.4
     * cannot declare that.
     *
     * @param ReassignBookingCommand $command
     * @param mixed                  $data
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

        $bookingId = (int)$command->getArg('id');

        foreach (['oldAppointment', 'newAppointment', 'existingAppointment'] as $key) {
            if (isset($data[$key]) && is_array($data[$key])) {
                $data[$key] = SensitiveDataService::stripStaffAppointmentFields($data[$key], $bookingId);
            }
        }

        return $data;
    }

    /**
     * @param DomainEventBus $eventBus
     * @param CommandResult  $result
     *
     * @return void
     */
    protected function emitSuccessEvent(DomainEventBus $eventBus, CommandResult $result)
    {
        $eventBus->emit('BookingReassigned', $result);
    }
}
