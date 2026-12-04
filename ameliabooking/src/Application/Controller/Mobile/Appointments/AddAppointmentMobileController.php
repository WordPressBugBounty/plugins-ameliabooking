<?php

namespace AmeliaBooking\Application\Controller\Mobile\Appointments;

use AmeliaBooking\Application\Commands\Booking\Appointment\AddAppointmentCommand;
use AmeliaBooking\Application\Commands\CommandResult;
use AmeliaBooking\Application\Controller\Mobile\MobileV1Controller;
use AmeliaBooking\Domain\Events\DomainEventBus;
use AmeliaVendor\Psr\Http\Message\ServerRequestInterface as Request;

class AddAppointmentMobileController extends MobileV1Controller
{
    /** @var string[] */
    public $allowedFields = [
        'serviceId',
        'providerId',
        'locationId',
        'bookingStart',
        'timeZone',
        'internalNotes',
    ];

    /**
     * @param array<string, mixed> $args
     */
    protected function instantiateCommand(Request $request, $args): AddAppointmentCommand
    {
        $command = new AddAppointmentCommand($args);

        $requestBody = $request->getParsedBody();
        $requestBody = is_array($requestBody) ? $requestBody : [];

        $this->setCommandFields($command, $requestBody);

        $bookings = [];

        foreach (!empty($requestBody['bookings']) ? (array)$requestBody['bookings'] : [] as $booking) {
            $bookings[] = is_array($booking) ? [
                'customerId' => !empty($booking['customerId']) ? (int)$booking['customerId'] : null,
                'persons'    => !empty($booking['persons']) ? max(1, (int)$booking['persons']) : 1,
                'extras'     => $this->getBookingExtras($booking['extras'] ?? []),
            ] : null;
        }

        $command->setField('bookings', $bookings ?: null);
        $command->setField('notifyParticipants', (int)($requestBody['notifyParticipants'] ?? 1));
        $command->setField('createPaymentLinks', true);
        $command->setField('recurring', []);
        $command->setField('isCart', false);

        return $command;
    }

    /**
     * @param mixed $extras
     *
     * @return array<int, array<string, int>>
     */
    private function getBookingExtras($extras): array
    {
        $bookingExtras = [];

        foreach (!empty($extras) ? (array)$extras : [] as $extra) {
            $bookingExtras[] = [
                'extraId'  => (int)filter_var($extra['extraId'] ?? 0, FILTER_VALIDATE_INT),
                'quantity' => (int)filter_var($extra['quantity'] ?? 0, FILTER_VALIDATE_INT),
            ];
        }

        return $bookingExtras;
    }

    protected function emitSuccessEvent(DomainEventBus $eventBus, CommandResult $result): void
    {
        if ($result->getResult() === CommandResult::RESULT_SUCCESS) {
            $eventBus->emit('AppointmentAdded', $result);
        }
    }
}
