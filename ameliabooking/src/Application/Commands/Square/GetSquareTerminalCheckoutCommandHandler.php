<?php

namespace AmeliaBooking\Application\Commands\Square;

use AmeliaBooking\Application\Commands\CommandHandler;
use AmeliaBooking\Application\Commands\CommandResult;
use AmeliaBooking\Application\Common\Exceptions\AccessDeniedException;
use AmeliaBooking\Application\Services\Payment\PaymentApplicationService;
use AmeliaBooking\Domain\Entity\Entities;
use AmeliaBooking\Infrastructure\Services\Payment\CurrencyService;
use AmeliaBooking\Infrastructure\Services\Payment\SquareService;
use Exception;
use Interop\Container\Exception\ContainerException;

/**
 * Class GetSquareTerminalCheckoutCommandHandler
 *
 * Polling fallback for Square Terminal checkout status.
 * If webhook has not marked the payment paid yet, COMPLETED does it here.
 *
 * @package AmeliaBooking\Application\Commands\Square
 */
class GetSquareTerminalCheckoutCommandHandler extends CommandHandler
{
    /**
     * @param GetSquareTerminalCheckoutCommand $command
     *
     * @return CommandResult
     * @throws AccessDeniedException
     * @throws ContainerException
     * @throws Exception
     */
    public function handle(GetSquareTerminalCheckoutCommand $command)
    {
        if (!$this->getContainer()->getPermissionsService()->currentUserCanWrite(Entities::FINANCE)) {
            throw new AccessDeniedException('You are not allowed to write Square terminal checkouts.');
        }

        $result = new CommandResult();

        /** @var SquareService $squareService */
        $squareService = $this->container->get('infrastructure.payment.square.service');

        $response = $squareService->getTerminalCheckout($command->getArg('checkoutId'));

        if (!empty($response['error'])) {
            $message = $response['message'] ?? 'Unable to retrieve Square terminal checkout.';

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

        /** @var CurrencyService $currencyService */
        $currencyService = $this->container->get('infrastructure.payment.currency.service');

        $checkout = $response['checkout'];
        $amount   = $checkout['amount'] !== null
            ? $currencyService->getAmountFromFractionalUnit($checkout['amount'], $checkout['currency'])
            : null;

        // Fallback when webhook is delayed/missed
        if ($checkout['status'] === 'COMPLETED') {
            /** @var PaymentApplicationService $paymentAS */
            $paymentAS = $this->container->get('application.payment.service');

            if (!$paymentAS->completeSquareTerminalPayment($checkout, $amount)) {
                $result->setResult(CommandResult::RESULT_ERROR);
                $result->setMessage('Cannot find payment for terminal checkout.');
                $result->setData(['success' => false]);

                return $result;
            }
        }

        // Covers a cancel from the terminal, or one that was still CANCEL_REQUESTED when it was asked for.
        if ($checkout['status'] === 'CANCELED') {
            /** @var PaymentApplicationService $paymentAS */
            $paymentAS = $this->container->get('application.payment.service');

            $paymentAS->releaseCanceledSquareTerminalCheckout((string)$checkout['id']);
        }

        $result->setResult(CommandResult::RESULT_SUCCESS);
        $result->setMessage('Successfully retrieved Square terminal checkout');
        $result->setData(
            [
                'success'      => true,
                'checkoutId'   => $checkout['id'],
                'status'       => $checkout['status'],
                'amount'       => $amount,
                'currency'     => $checkout['currency'],
                'paymentIds'   => $checkout['paymentIds'],
                'cancelReason' => $checkout['cancelReason'] ?? null,
            ]
        );

        return $result;
    }
}
