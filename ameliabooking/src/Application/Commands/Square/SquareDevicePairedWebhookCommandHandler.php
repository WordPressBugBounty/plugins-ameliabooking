<?php

namespace AmeliaBooking\Application\Commands\Square;

use AmeliaBooking\Application\Commands\CommandHandler;
use AmeliaBooking\Application\Commands\CommandResult;
use AmeliaBooking\Application\Common\Exceptions\AccessDeniedException;
use AmeliaBooking\Application\Services\Validation\ValidationService;
use AmeliaBooking\Infrastructure\Services\Payment\SquareService;
use Exception;
use Interop\Container\Exception\ContainerException;

/**
 * Class SquareDevicePairedWebhookCommandHandler
 *
 * Handles device.code.paired events forwarded by Amelia middleware.
 * Updates an already-saved device (created via CreateDeviceCode) with pairing details.
 *
 * @package AmeliaBooking\Application\Commands\Square
 */
class SquareDevicePairedWebhookCommandHandler extends CommandHandler
{
    /**
     * @param SquareDevicePairedWebhookCommand $command
     *
     * @return CommandResult
     * @throws AccessDeniedException
     * @throws ContainerException
     * @throws Exception
     */
    public function handle(SquareDevicePairedWebhookCommand $command)
    {
        $data = $command->getField('data');

        if (!ValidationService::verifySignature(json_encode($data), 'middleware', $command->getField('signature'))) {
            throw new AccessDeniedException('Signature mismatch.');
        }

        $result = new CommandResult();

        $deviceCodePayload = !empty($data['object']['device_code']) && is_array($data['object']['device_code'])
            ? $data['object']['device_code']
            : [];

        $deviceCode = [
            'id'       => $deviceCodePayload['id'] ?? null,
            'name'     => $deviceCodePayload['name'] ?? null,
            'code'     => $deviceCodePayload['code'] ?? null,
            'status'   => $deviceCodePayload['status'] ?? 'PAIRED',
            'deviceId' => $deviceCodePayload['device_id'] ?? null,
            'pairedAt' => $deviceCodePayload['paired_at'] ?? null,
        ];

        if (empty($deviceCode['deviceId'])) {
            $result->setResult(CommandResult::RESULT_ERROR);
            $result->setMessage('Device ID is missing from the pairing webhook payload.');
            $result->setData(['success' => false]);

            return $result;
        }

        /** @var SquareService $squareService */
        $squareService = $this->container->get('infrastructure.payment.square.service');

        $devices = $squareService->saveDevice($deviceCode);

        $result->setResult(CommandResult::RESULT_SUCCESS);
        $result->setMessage('Successfully paired Square device');
        $result->setData(
            [
                'success' => true,
                'devices' => $devices,
            ]
        );

        return $result;
    }
}
