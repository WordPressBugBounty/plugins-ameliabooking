<?php

namespace AmeliaBooking\Application\Controller\Mobile\Appointments;

use AmeliaBooking\Application\Commands\Booking\Appointment\UpdateAppointmentCommand;
use AmeliaBooking\Application\Commands\CommandResult;
use AmeliaBooking\Application\Controller\Mobile\MobileV1Controller;
use AmeliaBooking\Domain\Events\DomainEventBus;
use AmeliaVendor\Psr\Http\Message\ServerRequestInterface as Request;

class UpdateAppointmentMobileController extends MobileV1Controller
{
    /** @var string[] */
    public $allowedFields = [
        'bookings',
        'removedBookings',
        'bookingStart',
        'notifyParticipants',
        'internalNotes',
        'serviceId',
        'providerId',
        'locationId',
        'timeZone',
        'lessonSpace',
    ];

    /**
     * @param array<string, mixed> $args
     */
    protected function instantiateCommand(Request $request, $args): UpdateAppointmentCommand
    {
        $command = new UpdateAppointmentCommand($args);

        $requestBody = $request->getParsedBody();

        $this->setCommandFields($command, is_array($requestBody) ? $requestBody : []);

        $command->setField('id', (int)$args['id']);
        $command->setField('createPaymentLinks', true);

        return $command;
    }

    protected function emitSuccessEvent(DomainEventBus $eventBus, CommandResult $result): void
    {
        if ($result->getResult() === CommandResult::RESULT_SUCCESS) {
            $eventBus->emit('AppointmentEdited', $result);
        }
    }
}
