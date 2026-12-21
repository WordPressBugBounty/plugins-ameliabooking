<?php

namespace AmeliaBooking\Application\Controller\User\Provider;

use AmeliaBooking\Application\Commands\CommandResult;
use AmeliaBooking\Application\Commands\User\Provider\UpdateProviderCommand;
use AmeliaBooking\Application\Controller\Controller;
use AmeliaBooking\Domain\Events\DomainEventBus;
use AmeliaVendor\Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Class UpdateProviderController
 *
 * @package AmeliaBooking\Application\Controller\User
 */
class UpdateProviderController extends Controller
{
    /**
     * Fields whose null in the request clears the stored value, while leaving them out keeps it
     */
    private const CLEARABLE_FIELDS = [
        'phone',
        'badgeId',
        'zoomUserId',
        'appleCalendarId',
        'stripeConnect',
        'employeeAppleCalendar',
    ];

    /**
     * Fields for provider that can be received from front-end
     *
     * @var array
     */
    protected $allowedFields = [
        'type',
        'firstName',
        'lastName',
        'birthday',
        'email',
        'employeeAppleCalendar',
        'externalId',
        'locationId',
        'avatar',
        'phone',
        'countryPhoneIso',
        'note',
        'description',
        'gender',
        'serviceList',
        'weekDayList',
        'specialDayList',
        'removedSpecialDayList',
        'timeOutList',
        'periodList',
        'dayOffList',
        'removedDayOffList',
        'pictureFullPath',
        'pictureThumbPath',
        'zoomUserId',
        'appleCalendarId',
        'googleCalendarId',
        'googleCalendar',
        'outlookCalendar',
        'outlookCalendarId',
        'password',
        'sendEmployeePanelAccessEmail',
        'translations',
        'timeZone',
        'badgeId',
        'stripeConnect',
        'show'
    ];

    /**
     * Instantiates the Update Provider command to hand it over to the Command Handler
     *
     * @param Request $request
     * @param         $args
     *
     * @return UpdateProviderCommand
     * @throws \RuntimeException
     */
    protected function instantiateCommand(Request $request, $args): UpdateProviderCommand
    {
        $command = new UpdateProviderCommand($args);

        $requestBody = $request->getParsedBody();
        $sentFields  = is_array($requestBody) ? array_keys($requestBody) : [];

        $this->filter($requestBody);
        $this->setCommandFields($command, $requestBody);

        // setCommandFields() skips null values, but the admin form sends null for a cleared phone, badge or
        // integration. Keep those nulls so the handler can tell a cleared field from a partial update (panel
        // password change, admin note, calendar selection) that leaves it out and keeps the stored value.
        foreach (array_intersect(self::CLEARABLE_FIELDS, $sentFields) as $field) {
            $command->setField($field, $requestBody[$field]);
        }

        $command->setToken($request);

        return $command;
    }

    /**
     * @param DomainEventBus $eventBus
     * @param CommandResult  $result
     *
     * @return void
     */
    protected function emitSuccessEvent(DomainEventBus $eventBus, CommandResult $result)
    {
        $eventBus->emit('provider.updated', $result);
    }
}
