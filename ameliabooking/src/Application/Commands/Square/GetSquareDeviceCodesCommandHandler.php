<?php

namespace AmeliaBooking\Application\Commands\Square;

use AmeliaBooking\Application\Commands\CommandHandler;
use AmeliaBooking\Application\Commands\CommandResult;
use AmeliaBooking\Application\Common\Exceptions\AccessDeniedException;
use AmeliaBooking\Domain\Entity\Entities;
use AmeliaBooking\Infrastructure\Services\Payment\SquareService;
use Exception;
use Interop\Container\Exception\ContainerException;
use Square\Models\DeviceCodeStatus;

/**
 * Class GetSquareDeviceCodesCommandHandler
 *
 * @package AmeliaBooking\Application\Commands\Square
 */
class GetSquareDeviceCodesCommandHandler extends CommandHandler
{
    /**
     * @param GetSquareDeviceCodesCommand $command
     *
     * @return CommandResult
     * @throws AccessDeniedException
     * @throws ContainerException
     * @throws Exception
     */
    public function handle(GetSquareDeviceCodesCommand $command): CommandResult
    {
        $permissionsService = $this->getContainer()->getPermissionsService();

        $canReadSettings = $permissionsService->currentUserCanRead(Entities::SETTINGS);

        // Charging from the booking drawer needs the paired terminals, and that flow is authorized by finance
        // write access, so users who can charge may list terminals without having settings access.
        if (!$canReadSettings && !$permissionsService->currentUserCanWrite(Entities::FINANCE)) {
            throw new AccessDeniedException('You are not allowed to read Square devices.');
        }

        $result = new CommandResult();

        /** @var SquareService $squareService */
        $squareService = $this->container->get('infrastructure.payment.square.service');

        $response = $squareService->listDeviceCodes();

        if (!empty($response['error'])) {
            $message = $response['message'] ?? 'Unable to list Square device codes.';

            $result->setResult(CommandResult::RESULT_ERROR);
            $result->setMessage($message);
            $result->setData(
                [
                    'success' => false,
                    'message' => $message,
                    'devices' => $this->getVisibleDevices($response['devices'] ?? [], $canReadSettings),
                ]
            );

            return $result;
        }

        $result->setResult(CommandResult::RESULT_SUCCESS);
        $result->setMessage('Successfully retrieved Square device codes');
        $result->setData(
            [
                'success' => true,
                'devices' => $this->getVisibleDevices($response['devices'], $canReadSettings),
            ]
        );

        return $result;
    }

    /**
     * Users without settings access only need the paired terminals to charge on, not the pairing codes
     * that would let them sign another terminal in to the merchant's Square account.
     *
     * @param array $devices
     * @param bool  $canReadSettings
     *
     * @return array
     */
    private function getVisibleDevices(array $devices, bool $canReadSettings): array
    {
        if ($canReadSettings) {
            return $devices;
        }

        $pairedDevices = [];

        foreach ($devices as $device) {
            if (($device['status'] ?? null) !== DeviceCodeStatus::PAIRED || empty($device['deviceId'])) {
                continue;
            }

            $pairedDevices[] = array_merge($device, ['code' => null, 'pairBy' => null]);
        }

        return $pairedDevices;
    }
}
