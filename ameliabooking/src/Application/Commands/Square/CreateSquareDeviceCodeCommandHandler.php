<?php

namespace AmeliaBooking\Application\Commands\Square;

use AmeliaBooking\Application\Commands\CommandHandler;
use AmeliaBooking\Application\Commands\CommandResult;
use AmeliaBooking\Application\Common\Exceptions\AccessDeniedException;
use AmeliaBooking\Domain\Entity\Entities;
use AmeliaBooking\Infrastructure\Services\Payment\SquareService;
use Exception;
use Interop\Container\Exception\ContainerException;

/**
 * Class CreateSquareDeviceCodeCommandHandler
 *
 * @package AmeliaBooking\Application\Commands\Square
 */
class CreateSquareDeviceCodeCommandHandler extends CommandHandler
{
    /**
     * @param CreateSquareDeviceCodeCommand $command
     *
     * @return CommandResult
     * @throws AccessDeniedException
     * @throws ContainerException
     * @throws Exception
     */
    public function handle(CreateSquareDeviceCodeCommand $command)
    {
        if (!$this->getContainer()->getPermissionsService()->currentUserCanWrite(Entities::SETTINGS)) {
            throw new AccessDeniedException('You are not allowed to write settings.');
        }

        $result = new CommandResult();

        /** @var SquareService $squareService */
        $squareService = $this->container->get('infrastructure.payment.square.service');

        $response = $squareService->createDeviceCode((string)$command->getField('name'));

        if (!empty($response['error'])) {
            $message = $response['message'] ?? 'Unable to create Square device code.';

            $result->setResult(CommandResult::RESULT_ERROR);
            $result->setMessage($message);
            $result->setData(
                [
                    'success' => false,
                    'message' => $message,
                ]
            );

            return $result;
        }

        $result->setResult(CommandResult::RESULT_SUCCESS);
        $result->setMessage('Successfully created Square device code');
        $result->setData(
            [
                'success'    => true,
                'deviceCode' => $response['deviceCode'],
            ]
        );

        return $result;
    }
}
