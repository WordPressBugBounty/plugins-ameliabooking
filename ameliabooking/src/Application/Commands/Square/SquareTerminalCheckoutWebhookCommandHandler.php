<?php

namespace AmeliaBooking\Application\Commands\Square;

use AmeliaBooking\Application\Commands\CommandHandler;
use AmeliaBooking\Application\Commands\CommandResult;
use AmeliaBooking\Application\Common\Exceptions\AccessDeniedException;
use AmeliaBooking\Application\Services\Payment\PaymentApplicationService;
use AmeliaBooking\Application\Services\Validation\ValidationService;
use AmeliaBooking\Infrastructure\Services\Payment\CurrencyService;
use Exception;
use Interop\Container\Exception\ContainerException;

/**
 * Class SquareTerminalCheckoutWebhookCommandHandler
 *
 * Handles terminal.checkout.updated events forwarded by Amelia middleware.
 *
 * @package AmeliaBooking\Application\Commands\Square
 */
class SquareTerminalCheckoutWebhookCommandHandler extends CommandHandler
{
    private const PROCESSED_EVENTS_OPTION = 'amelia_square_terminal_webhook_events';

    private const EVENT_TTL_SECONDS = 604800;

    /**
     * @param SquareTerminalCheckoutWebhookCommand $command
     *
     * @return CommandResult
     * @throws AccessDeniedException
     * @throws ContainerException
     * @throws Exception
     */
    public function handle(SquareTerminalCheckoutWebhookCommand $command)
    {
        $data = $command->getField('data');

        if (!is_array($data)) {
            $data = [];
        }

        if (!ValidationService::verifySignature(json_encode($data), 'middleware', $command->getField('signature'))) {
            throw new AccessDeniedException('Signature mismatch.');
        }

        $result = new CommandResult();

        $eventId = $command->getField('event_id') ?: (!empty($data['event_id']) ? $data['event_id'] : null);

        if ($eventId && $this->wasEventProcessed((string)$eventId)) {
            $result->setResult(CommandResult::RESULT_SUCCESS);
            $result->setMessage('Duplicate webhook event ignored.');
            $result->setData(['success' => true, 'duplicate' => true]);

            return $result;
        }

        $checkoutPayload = !empty($data['object']['checkout']) && is_array($data['object']['checkout'])
            ? $data['object']['checkout']
            : [];

        $checkout = [
            'id'          => $checkoutPayload['id'] ?? null,
            'status'      => $checkoutPayload['status'] ?? null,
            'amount'      => isset($checkoutPayload['amount_money']['amount'])
                ? $checkoutPayload['amount_money']['amount']
                : null,
            'currency'    => $checkoutPayload['amount_money']['currency'] ?? null,
            'paymentIds'  => !empty($checkoutPayload['payment_ids']) && is_array($checkoutPayload['payment_ids'])
                ? $checkoutPayload['payment_ids']
                : [],
            'referenceId' => $checkoutPayload['reference_id'] ?? null,
        ];

        if (empty($checkout['id']) || empty($checkout['status'])) {
            $result->setResult(CommandResult::RESULT_ERROR);
            $result->setMessage('Checkout payload is incomplete.');
            $result->setData(['success' => false]);

            return $result;
        }

        $status = strtoupper((string)$checkout['status']);

        if (in_array($status, ['PENDING', 'IN_PROGRESS', 'CANCELED', 'CANCEL_REQUESTED'], true)) {
            if ($status === 'CANCELED') {
                /** @var PaymentApplicationService $paymentAS */
                $paymentAS = $this->container->get('application.payment.service');

                $paymentAS->releaseCanceledSquareTerminalCheckout((string)$checkout['id']);
            }

            if ($eventId) {
                $this->markEventProcessed((string)$eventId);
            }

            $result->setResult(CommandResult::RESULT_SUCCESS);
            $result->setMessage(
                in_array($status, ['CANCELED', 'CANCEL_REQUESTED'], true)
                    ? 'Checkout canceled; payment left pending.'
                    : 'Checkout still in progress.'
            );
            $result->setData(['success' => true, 'status' => $status]);

            return $result;
        }

        if ($status !== 'COMPLETED') {
            if ($eventId) {
                $this->markEventProcessed((string)$eventId);
            }

            $result->setResult(CommandResult::RESULT_SUCCESS);
            $result->setMessage('Checkout status ignored.');
            $result->setData(['success' => true, 'status' => $status]);

            return $result;
        }

        /** @var CurrencyService $currencyService */
        $currencyService = $this->container->get('infrastructure.payment.currency.service');

        $amount = $checkout['amount'] !== null
            ? $currencyService->getAmountFromFractionalUnit($checkout['amount'], $checkout['currency'])
            : null;

        /** @var PaymentApplicationService $paymentAS */
        $paymentAS = $this->container->get('application.payment.service');

        if (!$paymentAS->completeSquareTerminalPayment($checkout, $amount)) {
            $result->setResult(CommandResult::RESULT_ERROR);
            $result->setMessage('Cannot find payment for terminal checkout.');
            $result->setData(['success' => false]);

            return $result;
        }

        if ($eventId) {
            $this->markEventProcessed((string)$eventId);
        }

        $result->setResult(CommandResult::RESULT_SUCCESS);
        $result->setMessage('Successfully updated payment from terminal checkout.');
        $result->setData(['success' => true, 'status' => $status]);

        return $result;
    }

    /**
     * @param string $eventId
     *
     * @return bool
     */
    private function wasEventProcessed($eventId)
    {
        $events = get_option(self::PROCESSED_EVENTS_OPTION, []);

        return is_array($events) && isset($events[$eventId]);
    }

    /**
     * @param string $eventId
     *
     * @return void
     */
    private function markEventProcessed($eventId)
    {
        $events = get_option(self::PROCESSED_EVENTS_OPTION, []);

        if (!is_array($events)) {
            $events = [];
        }

        $events[$eventId] = time();

        $cutoff = time() - self::EVENT_TTL_SECONDS;
        foreach ($events as $id => $ts) {
            if ((int)$ts < $cutoff) {
                unset($events[$id]);
            }
        }

        update_option(self::PROCESSED_EVENTS_OPTION, $events, false);
    }
}
