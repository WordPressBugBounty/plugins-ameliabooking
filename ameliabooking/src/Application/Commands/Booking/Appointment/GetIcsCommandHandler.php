<?php

namespace AmeliaBooking\Application\Commands\Booking\Appointment;

use AmeliaBooking\Application\Common\Exceptions\AccessDeniedException;
use AmeliaBooking\Application\Commands\CommandHandler;
use AmeliaBooking\Application\Commands\CommandResult;
use AmeliaBooking\Application\Services\Booking\IcsApplicationService;
use AmeliaBooking\Domain\Common\Exceptions\InvalidArgumentException;
use AmeliaBooking\Infrastructure\Common\Exceptions\QueryExecutionException;
use Interop\Container\Exception\ContainerException;
use Slim\Exception\ContainerValueNotFoundException;
use UnexpectedValueException;

/**
 * Class GetIcsCommandHandler
 *
 * @package AmeliaBooking\Application\Commands\Booking\Appointment
 */
class GetIcsCommandHandler extends CommandHandler
{
    /**
     * @param GetIcsCommand $command
     *
     * @return CommandResult
     * @throws AccessDeniedException
     * @throws UnexpectedValueException
     * @throws ContainerValueNotFoundException
     * @throws InvalidArgumentException
     * @throws ContainerException
     * @throws QueryExecutionException
     */
    public function handle(GetIcsCommand $command): CommandResult
    {
        $result = new CommandResult();

        /** @var IcsApplicationService $icsService */
        $icsService = $this->container->get('application.ics.service');

        $result->setAttachment(true);

        $params = (array)$command->getField('params');

        $token = $params['token'] ?? null;

        // A null token would make getIcsData skip authorization (internal callers), so reject it here.
        if (!is_string($token) || $token === '') {
            throw new AccessDeniedException('You are not allowed to perform this action');
        }

        $result->setFile(
            $icsService->getIcsData(
                $params['type'] ?? null,
                $command->getArg('id'),
                !empty($params['recurring']) ? $params['recurring'] : [],
                false,
                $token,
                $params['recurringTokens'] ?? null
            )['translated'][0]
        );

        return $result;
    }
}
