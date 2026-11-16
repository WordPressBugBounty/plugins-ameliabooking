<?php

namespace AmeliaBooking\Application\Commands\Square;

use AmeliaBooking\Application\Commands\CommandHandler;
use AmeliaBooking\Application\Commands\CommandResult;
use AmeliaBooking\Application\Common\Exceptions\AccessDeniedException;
use AmeliaBooking\Application\Services\Payment\PaymentApplicationService;
use AmeliaBooking\Domain\Entity\Entities;
use AmeliaBooking\Infrastructure\Services\Payment\SquareService;
use Exception;
use Interop\Container\Exception\ContainerException;

/**
 * Class CancelSquareTerminalCheckoutCommandHandler
 *
 * Cancel a pending/in-progress Square Terminal checkout (seller abort).
 *
 * @package AmeliaBooking\Application\Commands\Square
 */
class CancelSquareTerminalCheckoutCommandHandler extends CommandHandler
{
    /**
     * @param CancelSquareTerminalCheckoutCommand $command
     *
     * @return CommandResult
     * @throws AccessDeniedException
     * @throws ContainerException
     * @throws Exception
     */
    public function handle(CancelSquareTerminalCheckoutCommand $command)
    {
        if (!$this->getContainer()->getPermissionsService()->currentUserCanWrite(Entities::FINANCE)) {
            throw new AccessDeniedException('You are not allowed to cancel Square terminal checkouts.');
        }

        $result = new CommandResult();

        /** @var SquareService $squareService */
        $squareService = $this->container->get('infrastructure.payment.square.service');

        $response = $squareService->cancelTerminalCheckout($command->getArg('checkoutId'));

        if (!empty($response['error'])) {
            $message = $response['message'] ?? 'Unable to cancel Square terminal checkout.';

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

        $checkout = $response['checkout'];

        // CANCEL_REQUESTED can still end as COMPLETED, so only a finished cancel releases the checkout.
        if ($checkout['status'] === 'CANCELED') {
            /** @var PaymentApplicationService $paymentAS */
            $paymentAS = $this->container->get('application.payment.service');

            $paymentAS->releaseCanceledSquareTerminalCheckout((string)$checkout['id']);
        }

        $result->setResult(CommandResult::RESULT_SUCCESS);
        $result->setMessage('Successfully canceled Square terminal checkout');
        $result->setData(
            [
                'success'      => true,
                'checkoutId'   => $checkout['id'],
                'status'       => $checkout['status'],
                'cancelReason' => $checkout['cancelReason'] ?? null,
            ]
        );

        return $result;
    }
}
