<?php

namespace AmeliaBooking\Application\Commands\Square;

use AmeliaBooking\Application\Commands\CommandHandler;
use AmeliaBooking\Application\Commands\CommandResult;
use AmeliaBooking\Application\Common\Exceptions\AccessDeniedException;
use AmeliaBooking\Application\Services\Payment\PaymentApplicationService;
use AmeliaBooking\Domain\Entity\Booking\Appointment\CustomerBooking;
use AmeliaBooking\Domain\Entity\Entities;
use AmeliaBooking\Domain\Services\Settings\SettingsService;
use AmeliaBooking\Domain\ValueObjects\Number\Float\Price;
use AmeliaBooking\Domain\ValueObjects\String\BookingStatus;
use AmeliaBooking\Infrastructure\Repository\Bookable\Service\PackageCustomerRepository;
use AmeliaBooking\Infrastructure\Repository\Booking\Appointment\CustomerBookingRepository;
use AmeliaBooking\Infrastructure\Repository\Payment\PaymentRepository;
use AmeliaBooking\Infrastructure\Services\Payment\CurrencyService;
use AmeliaBooking\Infrastructure\Services\Payment\SquareService;
use Exception;
use Interop\Container\Exception\ContainerException;

/**
 * Class CreateSquareTerminalCheckoutCommandHandler
 *
 * @package AmeliaBooking\Application\Commands\Square
 */
class CreateSquareTerminalCheckoutCommandHandler extends CommandHandler
{
    /**
     * @var array
     */
    public $mandatoryFields = [
        'deviceId',
    ];

    private const CANCEL_PENDING_MESSAGE = 'The previous terminal payment is still being canceled. Please try again in a moment.';

    private const PAYMENT_CHANGED_MESSAGE = 'The booking payment changed while the terminal payment was starting. Please try again.';

    /**
     * @param CreateSquareTerminalCheckoutCommand $command
     *
     * @return CommandResult
     * @throws AccessDeniedException
     * @throws ContainerException
     * @throws Exception
     */
    public function handle(CreateSquareTerminalCheckoutCommand $command)
    {
        if (!$this->getContainer()->getPermissionsService()->currentUserCanWrite(Entities::FINANCE)) {
            throw new AccessDeniedException('You are not allowed to create Square terminal checkouts.');
        }

        $this->checkMandatoryFields($command);


        /** @var PaymentApplicationService $paymentAS */
        $paymentAS = $this->container->get('application.payment.service');

        /** @var PaymentRepository $paymentRepository */
        $paymentRepository = $this->container->get('domain.payment.repository');

        $result = new CommandResult();

        $bookingId         = $command->getField('bookingId') ? (int)$command->getField('bookingId') : null;
        $packageCustomerId = $command->getField('packageCustomerId')
            ? (int)$command->getField('packageCustomerId')
            : null;
        $deviceId          = (string)$command->getField('deviceId');

        if (!$bookingId && !$packageCustomerId) {
            $result->setResult(CommandResult::RESULT_ERROR);
            $result->setMessage('Booking ID or package customer ID is required.');
            $result->setData(
                [
                    'success' => false,
                    'message' => 'Booking ID or package customer ID is required.',
                ]
            );

            return $result;
        }

        /** @var SettingsService $settingsService */
        $settingsService = $this->container->get('domain.settings.service');
        $squareSettings  = $settingsService->getCategorySettings('payments')['square'];

        if (empty($squareSettings['enabled']) || empty($squareSettings['accessToken']) || empty($squareSettings['locationId'])) {
            $result->setResult(CommandResult::RESULT_ERROR);
            $result->setMessage('Square is not connected.');
            $result->setData(['success' => false, 'message' => 'Square is not connected.']);

            return $result;
        }

        $devices = $squareSettings['devices'] ?? [];
        $paired  = false;

        foreach ($devices as $device) {
            if (!empty($device['deviceId']) && $device['deviceId'] === $deviceId && ($device['status'] ?? null) === 'PAIRED') {
                $paired = true;
                break;
            }
        }

        if (!$paired) {
            $result->setResult(CommandResult::RESULT_ERROR);
            $result->setMessage('Selected terminal is not paired.');
            $result->setData(['success' => false, 'message' => 'Selected terminal is not paired.']);

            return $result;
        }

        $entityId   = $packageCustomerId ?: $bookingId;
        $entityType = $packageCustomerId ? Entities::PACKAGE : Entities::APPOINTMENT;
        $orderRefId = (string)$entityId;

        if ($packageCustomerId) {
            /** @var PackageCustomerRepository $packageCustomerRepository */
            $packageCustomerRepository = $this->container->get('domain.bookable.packageCustomer.repository');
            $packageCustomers          = $packageCustomerRepository->getFiltered(
                [$packageCustomerId],
                ['fetchPackageServices' => true]
            );

            $packagePurchase = $packageCustomers->toArray()[0];
            $packageStatus   = !empty($packagePurchase['status']) ? $packagePurchase['status'] : null;

            if ($packageStatus !== BookingStatus::APPROVED) {
                $result->setResult(CommandResult::RESULT_ERROR);
                $result->setMessage('Package booking cannot be charged.');
                $result->setData(['success' => false, 'message' => 'Package booking cannot be charged.']);

                return $result;
            }
        } else {
            /** @var CustomerBookingRepository $bookingRepository */
            $bookingRepository = $this->container->get('domain.booking.customerBooking.repository');

            /** @var CustomerBooking|null $bookingEntity */
            $bookingEntity = $bookingRepository->getById($bookingId);

            $bookingStatus = $bookingEntity->getStatus() ? $bookingEntity->getStatus()->getValue() : null;

            if (in_array($bookingStatus, [BookingStatus::CANCELED, BookingStatus::REJECTED, BookingStatus::NO_SHOW], true)) {
                $result->setResult(CommandResult::RESULT_ERROR);
                $result->setMessage('Booking cannot be charged.');
                $result->setData(['success' => false, 'message' => 'Booking cannot be charged.']);

                return $result;
            }
        }

        $settlement = $paymentAS->prepareSquareTerminalSettlementPayments($entityId, $entityType);

        $due                  = $settlement['due'];
        $lineItems            = $settlement['lineItems'];
        $settlementPaymentIds = $settlement['settlementPaymentIds'];
        $ameliaPaymentId      = $settlement['ameliaPaymentId'];
        $priorCheckoutId      = $settlement['priorCheckoutId'];

        if ($due <= 0 || !$ameliaPaymentId) {
            $result->setResult(CommandResult::RESULT_ERROR);
            $result->setMessage('Nothing due for this booking.');
            $result->setData(['success' => false, 'message' => 'Nothing due for this booking.']);

            return $result;
        }

        /** @var CurrencyService $currencyService */
        $currencyService = $this->container->get('infrastructure.payment.currency.service');
        $amountCents     = 0;
        $squareLineItems = [];
        foreach ($lineItems as $lineItem) {
            $lineItemAmount = (int)$currencyService->getAmountInFractionalUnit(new Price($lineItem['amount']));
            $amountCents += $lineItemAmount;
            $squareLineItems[] = [
                'name'   => $lineItem['name'],
                'amount' => $lineItemAmount,
            ];
        }
        $currency = $settingsService->getCategorySettings('payments')['currency'];

        /** @var SquareService $squareService */
        $squareService = $this->container->get('infrastructure.payment.square.service');

        if ($priorCheckoutId) {
            // Settle the booking's previous checkout before touching the selected terminal, so a paid or
            // relocated charge never cancels another booking's checkout there.
            $existingResult = $this->resolveExistingTerminalCheckout(
                $squareService,
                $paymentAS,
                $currencyService,
                $priorCheckoutId,
                $deviceId,
                $due,
                $ameliaPaymentId,
                $currency
            );

            if ($existingResult) {
                return $existingResult;
            }
        }

        // Starting a charge replaces whatever is left on the terminal (e.g. a booking whose drawer was
        // closed mid-payment); otherwise the device would ask for that booking's amount first.
        $deviceBusyResult = $this->cancelOtherTerminalCheckouts($squareService, $deviceId, null);

        if ($deviceBusyResult) {
            return $deviceBusyResult;
        }
        // CANCELED (or other terminal state): start a new logical attempt.

        // A canceled checkout is cleared from its payment row, so the row alone can repeat across attempts,
        // and Square answers a repeated key with the old canceled checkout instead of starting a new one.
        $idempotencyKey = $priorCheckoutId
            ? 'amelia_sq_checkout_' . $ameliaPaymentId . '_' . $priorCheckoutId
            : 'amelia_sq_checkout_' . $ameliaPaymentId . '_' . uniqid();

        $response = $squareService->createTerminalCheckout(
            $deviceId,
            $amountCents,
            (string)$ameliaPaymentId,
            $squareLineItems,
            $idempotencyKey,
            $orderRefId
        );

        if (!empty($response['error'])) {
            $message = $response['message'] ?? 'Unable to create Square terminal checkout.';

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

        $checkout   = $response['checkout'];
        $checkoutId = $checkout['id'];

        // The row is only stamped while it still holds the checkout it had when this charge picked it. A
        // canceled checkout's release (e.g. a late webhook) may have deleted or restored it meanwhile; the
        // new checkout would then point at a row that can't record the payment, so it is withdrawn.
        foreach ($settlementPaymentIds as $settlementPaymentId) {
            if (
                !$paymentRepository->updateFieldsIfTransactionId(
                    (int)$settlementPaymentId,
                    $priorCheckoutId ?: null,
                    ['transactionId' => $checkoutId]
                )
            ) {
                $squareService->cancelTerminalCheckout($checkoutId);

                return $this->getErrorResult(self::PAYMENT_CHANGED_MESSAGE);
            }
        }

        $result->setResult(CommandResult::RESULT_SUCCESS);
        $result->setMessage('Successfully created Square terminal checkout');
        $result->setData(
            [
                'success'    => true,
                'checkoutId' => $checkoutId,
                'status'     => $checkout['status'],
                'amount'     => $due,
                'paymentId'  => $ameliaPaymentId,
                'currency'   => $currency,
            ]
        );

        return $result;
    }

    /**
     * Return a CommandResult when an existing Terminal checkout should short-circuit create, or null when
     * a new checkout may be started on the selected device (prior one canceled, moved away, or unknown).
     *
     * @param SquareService              $squareService
     * @param PaymentApplicationService  $paymentAS
     * @param CurrencyService            $currencyService
     * @param string                     $priorCheckoutId
     * @param string                     $deviceId        Terminal selected for this charge
     * @param float                      $due
     * @param int                        $ameliaPaymentId
     * @param string                     $currency
     *
     * @return CommandResult|null
     * @throws Exception
     */
    private function resolveExistingTerminalCheckout(
        SquareService $squareService,
        PaymentApplicationService $paymentAS,
        CurrencyService $currencyService,
        $priorCheckoutId,
        string $deviceId,
        $due,
        $ameliaPaymentId,
        $currency
    ): ?CommandResult {
        $result   = new CommandResult();
        $existing = $squareService->getTerminalCheckout($priorCheckoutId);

        if (!empty($existing['error'])) {
            $message = $existing['message'] ?? 'Unable to verify existing Square terminal checkout.';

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

        $existingCheckout = $existing['checkout'];
        $existingStatus   = $existingCheckout['status'];

        // A cancellation still in progress can end as CANCELED or COMPLETED, so neither reuse the checkout
        // nor charge again until Square settles it; staff retry and land in one of the branches below.
        if ($existingStatus === 'CANCEL_REQUESTED') {
            return $this->getErrorResult(self::CANCEL_PENDING_MESSAGE);
        }

        $isActive = in_array($existingStatus, ['PENDING', 'IN_PROGRESS'], true);

        if ($isActive && $existingCheckout['deviceId'] !== $deviceId) {
            // Staff picked another terminal, so move the charge: free the old one and start fresh here.
            $cancelResponse = $squareService->cancelTerminalCheckout($existingCheckout['id']);

            if (!empty($cancelResponse['error'])) {
                return $this->getErrorResult(
                    'This booking is being charged on another terminal. Finish or cancel it there, then try again.'
                );
            }

            // Until the old terminal confirms, the customer can still complete that payment, so charging
            // here as well could take the same amount twice.
            if ($cancelResponse['checkout']['status'] !== 'CANCELED') {
                return $this->getErrorResult(self::CANCEL_PENDING_MESSAGE);
            }

            return null;
        }

        if ($isActive) {
            // Reuse the in-flight checkout, clearing anything queued ahead of it on this terminal.
            $deviceBusyResult = $this->cancelOtherTerminalCheckouts($squareService, $deviceId, $existingCheckout['id']);

            if ($deviceBusyResult) {
                return $deviceBusyResult;
            }

            $result->setResult(CommandResult::RESULT_SUCCESS);
            $result->setMessage('Square terminal checkout already in progress');
            $result->setData(
                [
                    'success'    => true,
                    'checkoutId' => $existingCheckout['id'],
                    'status'     => $existingCheckout['status'],
                    'amount'     => $due,
                    'paymentId'  => $ameliaPaymentId,
                    'currency'   => $currency,
                ]
            );

            return $result;
        }

        if ($existingStatus === 'COMPLETED') {
            $amount = $existingCheckout['amount'] !== null
                ? $currencyService->getAmountFromFractionalUnit(
                    $existingCheckout['amount'],
                    $existingCheckout['currency']
                )
                : $due;
            $paymentAS->completeSquareTerminalPayment($existingCheckout, $amount);

            $result->setResult(CommandResult::RESULT_SUCCESS);
            $result->setMessage('Square terminal checkout already completed');
            $result->setData(
                [
                    'success'    => true,
                    'checkoutId' => $existingCheckout['id'],
                    'status'     => $existingCheckout['status'],
                    'amount'     => $amount,
                    'paymentId'  => $ameliaPaymentId,
                    'currency'   => $currency,
                ]
            );

            return $result;
        }

        return null;
    }

    /**
     * Cancel active checkouts on the device that belong to another charge, or return an error result
     * when the device cannot be cleared.
     *
     * @param SquareService $squareService
     * @param string        $deviceId
     * @param string|null   $keepCheckoutId Checkout of the charge being started, which may be reused
     *
     * @return CommandResult|null
     * @throws Exception
     */
    private function cancelOtherTerminalCheckouts(
        SquareService $squareService,
        string $deviceId,
        ?string $keepCheckoutId
    ): ?CommandResult {
        $activeCheckoutIds = $squareService->getActiveTerminalCheckoutIds($deviceId);
        $message           = null;

        if ($activeCheckoutIds === null) {
            $message = 'Unable to check the terminal for other payments. Please try again.';
        } else {
            foreach ($activeCheckoutIds as $activeCheckoutId) {
                if ($activeCheckoutId === $keepCheckoutId) {
                    continue;
                }

                if (!empty($squareService->cancelTerminalCheckout($activeCheckoutId)['error'])) {
                    $message = 'The terminal is busy with another payment. Finish or cancel it on the terminal, then try again.';
                    break;
                }
            }
        }

        return $message === null ? null : $this->getErrorResult($message);
    }

    /**
     * @param string $message
     *
     * @return CommandResult
     */
    private function getErrorResult(string $message): CommandResult
    {
        $result = new CommandResult();
        $result->setResult(CommandResult::RESULT_ERROR);
        $result->setMessage($message);
        $result->setData(['success' => false, 'message' => $message]);

        return $result;
    }
}
