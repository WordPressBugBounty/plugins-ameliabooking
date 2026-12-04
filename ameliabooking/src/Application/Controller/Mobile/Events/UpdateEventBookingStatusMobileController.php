<?php

namespace AmeliaBooking\Application\Controller\Mobile\Events;

use AmeliaBooking\Application\Commands\Booking\Event\UpdateEventBookingCommand;
use AmeliaBooking\Application\Commands\CommandResult;
use AmeliaBooking\Application\Controller\Mobile\MobileV1Controller;
use AmeliaBooking\Domain\Events\DomainEventBus;
use AmeliaVendor\Psr\Http\Message\ServerRequestInterface as Request;

class UpdateEventBookingStatusMobileController extends MobileV1Controller
{
    /** @var string[] */
    public $allowedFields = ['status'];

    /**
     * @param array<string, mixed> $args
     */
    protected function instantiateCommand(Request $request, $args): UpdateEventBookingCommand
    {
        $command = new UpdateEventBookingCommand($args);

        $requestBody = $request->getParsedBody();
        $this->setCommandFields($command, $requestBody);
        $command->setField('bookings', [['status' => $command->getField('status')]]);

        return $command;
    }

    protected function emitSuccessEvent(DomainEventBus $eventBus, CommandResult $result): void
    {
        $eventBus->emit('EventBookingEdited', $result);
    }
}
