<?php

namespace AmeliaBooking\Application\Controller\Mobile\Users;

use AmeliaBooking\Application\Commands\User\Customer\UpdateCustomerNoteCommand;
use AmeliaBooking\Application\Controller\Mobile\MobileV1Controller;
use AmeliaVendor\Psr\Http\Message\ServerRequestInterface as Request;

/**
 * POST /mobile/v1/customers/{id}/note — replaces the customer's note.
 */
class UpdateCustomerNoteMobileController extends MobileV1Controller
{
    /** @var string[] */
    public $allowedFields = [
        'note',
    ];

    /**
     * @param array<string, mixed> $args
     */
    protected function instantiateCommand(Request $request, $args): UpdateCustomerNoteCommand
    {
        $command = new UpdateCustomerNoteCommand($args);

        $requestBody = $request->getParsedBody();
        $this->setCommandFields($command, is_array($requestBody) ? $requestBody : []);

        return $command;
    }
}
