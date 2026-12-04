<?php

namespace AmeliaBooking\Application\Controller\Mobile\Bookings;

use AmeliaBooking\Application\Commands\Booking\Appointment\UpdateBookingStatusCommand;
use AmeliaBooking\Application\Commands\CommandResult;
use AmeliaBooking\Application\Controller\Mobile\MobileV1Controller;
use AmeliaBooking\Domain\Events\DomainEventBus;
use AmeliaVendor\Psr\Http\Message\ServerRequestInterface as Request;

class UpdateBookingStatusMobileController extends MobileV1Controller
{
    /** @var string[] */
    public $allowedFields = ['status'];

    /**
     * @param array<string, mixed> $args
     */
    protected function instantiateCommand(Request $request, $args): UpdateBookingStatusCommand
    {
        $command = new UpdateBookingStatusCommand($args);

        $requestBody = $request->getParsedBody();
        $this->setCommandFields($command, $requestBody);

        return $command;
    }

    protected function emitSuccessEvent(DomainEventBus $eventBus, CommandResult $result): void
    {
        $eventBus->emit('BookingStatusUpdated', $result);
    }
}
