<?php

namespace AmeliaBooking\Application\Controller\Mobile\Users;

use AmeliaBooking\Application\Commands\User\Customer\AddCustomerCommand;
use AmeliaBooking\Application\Controller\Mobile\MobileV1Controller;
use AmeliaVendor\Psr\Http\Message\ServerRequestInterface as Request;

class AddCustomerMobileController extends MobileV1Controller
{
    /** @var string[] */
    public $allowedFields = [
        'firstName',
        'lastName',
        'email',
        'phone',
        'countryPhoneIso',
        'note',
    ];

    /**
     * @param array<string, mixed> $args
     */
    protected function instantiateCommand(Request $request, $args): AddCustomerCommand
    {
        $command = new AddCustomerCommand($args);

        $requestBody = $request->getParsedBody();
        $this->setCommandFields($command, is_array($requestBody) ? $requestBody : []);
        $command->setField('externalId', null);

        return $command;
    }
}
