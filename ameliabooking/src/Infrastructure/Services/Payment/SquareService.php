<?php

/**
 * @copyright © Melograno Ventures. All rights reserved.
 * @licence   See LICENCE.md for license details.
 */

namespace AmeliaBooking\Infrastructure\Services\Payment;

use AmeliaBooking\Domain\Services\DateTime\DateTimeService;
use AmeliaBooking\Domain\Services\Logger\LoggerInterface;
use AmeliaBooking\Domain\Services\Payment\AbstractPaymentService;
use AmeliaBooking\Domain\Services\Payment\PaymentServiceInterface;
use AmeliaBooking\Domain\Services\Settings\SettingsService;
use AmeliaBooking\Domain\ValueObjects\Number\Float\Price;
use AmeliaBooking\Infrastructure\Services\Middleware\MiddlewareConnectService;
use Exception;
use Square\Environment;
use Square\Exceptions\ApiException;
use Square\Http\ApiResponse;
use Square\Models\Address;
use Square\Models\CheckoutOptions;
use Square\Models\CompletePaymentRequest;
use Square\Models\CreateOrderRequest;
use Square\Models\CreatePaymentLinkRequest;
use Square\Models\CreatePaymentRequest;
use Square\Models\Location;
use Square\Models\Money;
use Square\Models\Order;
use Square\Models\OrderLineItem;
use Square\Models\Payment;
use Square\Models\PaymentLink;
use Square\Models\PrePopulatedData;
use Square\Models\ApplicationType;
use Square\Models\ComponentComponentType;
use Square\Models\CreateDeviceCodeRequest;
use Square\Models\CreateTerminalCheckoutRequest;
use Square\Models\DeviceCheckoutOptions;
use Square\Models\DeviceCode;
use Square\Models\DeviceCodeStatus;
use Square\Models\DeviceStatusCategory;
use Square\Models\ProductType;
use Square\Models\RefundPaymentRequest;
use Square\Models\RegisterDomainRequest;
use Square\Models\SearchTerminalCheckoutsRequest;
use Square\Models\TerminalCheckout;
use Square\Models\TerminalCheckoutQuery;
use Square\Models\TerminalCheckoutQueryFilter;
use Square\Models\UpdatePaymentLinkRequest;
use Square\SquareClient;

/**
 * Class SquareService
 */
class SquareService extends AbstractPaymentService implements PaymentServiceInterface
{
    public const COMPLETED_PAYMENT_STATUS = 'COMPLETED';

    /**
     * Source types that must not finalize a booking even once Square reports them as COMPLETED.
     * ACH debits can still be returned by the bank days after Square completes them.
     *
     * @var string[]
     */
    public const REJECTED_SOURCE_TYPES = ['BANK_ACCOUNT'];

    /**
     * @var SquareMiddlewareService $middlewareService
     */
    private $middlewareService;

    /**
     * SquareService constructor.
     *
     * @param SettingsService $settingsService
     * @param CurrencyService $currencyService
     * @param LoggerInterface $logger
     * @param MiddlewareConnectService $connectService
     */
    public function __construct(
        SettingsService $settingsService,
        CurrencyService $currencyService,
        LoggerInterface $logger,
        MiddlewareConnectService $connectService
    ) {
        parent::__construct($settingsService, $currencyService, $logger);
        $this->middlewareService = new SquareMiddlewareService($settingsService, $logger, $connectService);
    }

    /**
     *
     * @return mixed
     * @throws Exception
     */
    public function getClient()
    {
        $squareSettings = $this->settingsService->getCategorySettings('payments')['square'];
        $accessToken    = $this->middlewareService->getAccessToken($squareSettings['accessToken']);

        return new SquareClient(
            [
                'accessToken' => $accessToken['access_token'],
                'environment' => $squareSettings['testMode'] ? Environment::SANDBOX : Environment::PRODUCTION
            ]
        );
    }

    /**
     * @param string $apiName
     * @param string $functionName
     * @param array $args
     *
     * @return ApiResponse
     * @throws Exception
     */
    private function getApiResponse($apiName, $functionName, $args)
    {
        $client = $this->getClient();
        /** @var ApiResponse $response */
        $response = call_user_func_array([$client->{$apiName}(), $functionName], $args);
        if ($response->getStatusCode() === 401) {
            $this->refreshAccessToken();
            $client   = $this->getClient();
            $response = call_user_func_array([$client->{$apiName}(), $functionName], $args);
        }

        return $response;
    }

    /**
     *
     * @return Location
     * @throws Exception
     */
    private function getLocation()
    {
        $locationId = $this->settingsService->getCategorySettings('payments')['square']['locationId'];

        $apiResponse = $this->getApiResponse('getLocationsApi', 'retrieveLocation', [$locationId]);

        return $apiResponse->isSuccess() ? $apiResponse->getResult()->getLocation() : null;
    }

    public function preparePaymentRequest($data, $amount, $reservation, $additionalInformation): ?ApiResponse
    {
        $bookingId = $reservation->getBooking() && $reservation->getBooking()->getId() ?
            $reservation->getBooking()->getId()->getValue() : '';

        $customer = $reservation->getPayer();
        $customerEmail = '';
        if ($customer && $customer->getEmail() && $customer->getEmail()->getValue()) {
            $customerEmail = $customer->getEmail()->getValue();
        }
        $location = $this->getLocation();
        if (!$location) {
            return null;
        }
        $locationId = $location->getId();

        $currency = $location->getCurrency();
        $money = new Money();
        $money->setCurrency($currency);
        $money->setAmount((int)$amount);

        $appointment = new OrderLineItem(1);
        $appointment->setName(
            $additionalInformation['description'] ?: $reservation->getBookable()->getName()->getValue()
        );
        $appointment->setBasePriceMoney($money);

        $order = new Order($locationId);
        $order->setReferenceId(" . $bookingId . ");
        $order->setLineItems([$appointment]);

        if (!empty($data['metaData'])) {
            $order->setMetadata($data['metaData']);
        }

        $ordersApi = $this->getClient()->getOrdersApi();
        $request = new CreateOrderRequest();
        $request->setOrder($order);
        $responseOrder = $ordersApi->createOrder($request);
        $orderResponse = $responseOrder->getResult();

        $address = new Address();
        if ($customer->getFirstName() && $customer->getFirstName()->getValue()) {
            $address->setFirstName($customer->getFirstName()->getValue());
        }

        if ($customer->getLastName() && $customer->getLastName()->getValue()) {
            $address->setLastName($customer->getLastName()->getValue());
        }

        $client = $this->getClient();
        $paymentsApi = $client->getPaymentsApi();
        $paymentData = new CreatePaymentRequest($data['sourceId'], $data['idempotencyKey']);

        $paymentData->setBillingAddress($address);
        $paymentData->setBuyerEmailAddress($customerEmail);
        $paymentData->setOrderId($orderResponse->getOrder()->getId());
        $paymentData->setSourceId($data['sourceId']);
        $paymentData->setIdempotencyKey($data['idempotencyKey']);
        $paymentData->setAmountMoney($money);
        $paymentData->setLocationId($locationId);
        $paymentData->setAutocomplete(true);
        $paymentData->setNote("Amelia - Booking " . $bookingId);

        return $paymentsApi->createPayment($paymentData);
    }

    /**
     * @param array $data
     * @param array $transfers
     *
     * @return ApiResponse|null
     * @throws Exception
     */
    public function execute($data, &$transfers)
    {
        // Monetary amounts are specified in the smallest unit of the applicable currency.
        // This amount is in cents
        // Set currency to the currency for the location
        $location = $this->getLocation();
        if (!$location) {
            return null;
        }
        $currency = $location->getCurrency();
        $price    = new Money();
        $price->setCurrency($currency);
        $price->setAmount($data['amount']);

        $appointment = new OrderLineItem(1);
        $appointment->setName($data['description']);
        $appointment->setBasePriceMoney($price);

        // Create a new order and add the line items as necessary.
        $order = new Order($location->getId());
        $order->setLineItems([$appointment]);
        if (!empty($data['metaData'])) {
            $order->setMetadata($data['metaData']);
        }

        $checkoutOptions = new CheckoutOptions();
        $checkoutOptions->setRedirectUrl($data['redirectUrl']);

        $paymentLinkRequest = new CreatePaymentLinkRequest();
        $paymentLinkRequest->setIdempotencyKey(uniqid());
        $paymentLinkRequest->setOrder($order);

        $paymentLinkRequest->setCheckoutOptions($checkoutOptions);
        if (!empty($data['customer'])) {
            $prePopulatedData = new PrePopulatedData();
            if (!empty($data['customer']['phone'])) {
                $prePopulatedData->setBuyerPhoneNumber($data['customer']['phone']);
            }
            if (!empty($data['customer']['email'])) {
                $prePopulatedData->setBuyerEmail($data['customer']['email']);
            }
            $address = new Address();
            if (!empty($data['customer']['firstName'])) {
                $address->setFirstName($data['customer']['firstName']);
            }
            if (!empty($data['customer']['lastName'])) {
                $address->setLastName($data['customer']['lastName']);
            }
            $prePopulatedData->setBuyerAddress($address);
            $paymentLinkRequest->setPrePopulatedData($prePopulatedData);
        }

        try {
            $response = $this->getApiResponse('getCheckoutApi', 'createPaymentLink', [$paymentLinkRequest]);
        } catch (Exception $e) {
            $this->logger->error('Square payment link creation failed', ['gateway' => 'square', 'exception' => $e]);

            throw $e;
        }

        if (!($response && $response->isSuccess())) {
            $this->logger->error(
                'Square payment link creation failed',
                [
                    'gateway' => 'square',
                    'error'   => $response ? $this->getErrorMessage($response) : 'empty_response',
                ]
            );
        }

        return $response;
    }


    /**
     * @param PaymentLink $paymentLink
     * @param string $redirectUrl
     *
     * @return ApiResponse|null
     * @throws Exception
     */
    public function updatePaymentLink($paymentLink, $redirectUrl, $paymentId)
    {
        if (!$paymentLink) {
            return null;
        }

        if ($paymentId) {
            $paymentLink->setPaymentNote("Amelia - Transaction " . $paymentId);
        }

        if ($redirectUrl) {
            $checkoutOptions = $paymentLink->getCheckoutOptions();
            $checkoutOptions->setRedirectUrl($redirectUrl);
            $paymentLink->setCheckoutOptions($checkoutOptions);
        }

        $updatePaymentResponse = new UpdatePaymentLinkRequest($paymentLink);

        return $this->getApiResponse('getCheckoutApi', 'updatePaymentLink', [$paymentLink->getId(), $updatePaymentResponse]);
    }

    /**
     * @param $data
     *
     * @return array
     * @throws Exception
     */
    public function getPaymentLink($data)
    {
        $transfers = [];

        $apiResponse = $this->execute($data, $transfers);

        if ($apiResponse && $apiResponse->isSuccess() && $apiResponse->getResult() && $apiResponse->getResult()->getPaymentLink()) {
            /**@var PaymentLink $paymentLink */
            $paymentLink = $apiResponse->getResult()->getPaymentLink();

            $orderId = $paymentLink->getOrderId();

            $this->updatePaymentLink($paymentLink, $data['redirectUrl'] . '&squareOrderId=' . $orderId, !empty($data['paymentId']) ? $data['paymentId'] : null);

            return [
                'link' => $paymentLink->getUrl(),
                'status' => 200,
                'orderId' => $orderId,
            ];
        }

        return [
            'message' => $apiResponse ? $this->getErrorMessage($apiResponse) : null,
            'status' => $apiResponse ? $apiResponse->getStatusCode() : null
        ];
    }

    /**
     *
     * @param string $orderId
     * @return ApiResponse
     *
     * @throws ApiException
     * @throws Exception
     */
    public function getOrderResponse($orderId)
    {
        return $this->getApiResponse('getOrdersApi', 'retrieveOrder', [$orderId]);
    }

    /**
     *
     * @param string $paymentId
     * @return ApiResponse
     *
     * @throws ApiException
     * @throws Exception
     */
    public function completePayment($paymentId)
    {
        return $this->getApiResponse('getPaymentsApi', 'completePayment', [$paymentId, new CompletePaymentRequest()]);
    }

    /**
     * @param string $paymentId
     *
     * @return ApiResponse
     *
     * @throws ApiException
     * @throws Exception
     */
    public function getPayment($paymentId): ApiResponse
    {
        return $this->getApiResponse('getPaymentsApi', 'getPayment', [$paymentId]);
    }

    /**
     * Whether a Square Payment may finalize an Amelia booking as paid.
     * Requires a settled COMPLETED status from a source whose funds cannot be pulled back.
     *
     * @param Payment|null $payment
     *
     * @return bool
     */
    public function isAcceptablePayment($payment): bool
    {
        if (!$payment instanceof Payment) {
            return false;
        }

        $sourceType = $payment->getSourceType();

        return $payment->getStatus() === self::COMPLETED_PAYMENT_STATUS &&
            !in_array($sourceType, self::REJECTED_SOURCE_TYPES, true);
    }

    /**
     * @param array $data
     *
     * @return array
     * @throws Exception
     */
    public function refund($data)
    {
        $location = $this->getLocation();
        $currency = $location->getCurrency();

        $money = new Money();
        $money->setAmount(intval($this->currencyService->getAmountInFractionalUnit(new Price($data['amount']))));
        $money->setCurrency($currency);

        $body = new RefundPaymentRequest(uniqid(), $money);
        $body->setPaymentId($data['id']);

        try {
            $apiResponse = $this->getApiResponse('getRefundsApi', 'refundPayment', [$body]);
        } catch (Exception $e) {
            $this->logger->error('Square refund failed', ['gateway' => 'square', 'exception' => $e]);

            throw $e;
        }

        if (!$apiResponse->isSuccess()) {
            $this->logger->error('Square refund failed', ['gateway' => 'square', 'error' => $this->getErrorMessage($apiResponse)]);
        }

        return ['error' => $apiResponse->isSuccess() ? false : $this->getErrorMessage($apiResponse)];
    }

    /**
     *
     * @param ApiResponse $response
     * @return string
     *
     * @throws Exception
     */
    public function getErrorMessage($response)
    {
        $errors = $response->getErrors();
        $errors =  array_map(
            function ($error) {
                return $error->getDetail();
            },
            $errors
        );
        return implode('; ', $errors);
    }

    /**
     *
     *
     * @return array
     *
     * @throws Exception
     */
    public function getLocations()
    {
        $apiResponse = $this->getApiResponse('getLocationsApi', 'listLocations', []);

        $result = $apiResponse->isSuccess() ? $apiResponse->getResult() : null;
        return $result ? $result->getLocations() : [];
    }


    /**
     * @param string $id
     * @param array|null $transfers
     *
     * @return mixed
     * @throws Exception
     */
    public function getTransactionAmount($id, $transfers)
    {
        $apiResponse = $this->getApiResponse('getPaymentsApi', 'getPayment', [$id]);

        if ($apiResponse->isSuccess() && $apiResponse->getResult()) {
            return $apiResponse->getResult()->getPayment()->getAmountMoney()->getAmount() / 100;
        }

        return null;
    }

    /**
     *
     * @return boolean
     *
     * @throws Exception
     */
    public function disconnectAccount($fromSquare = false)
    {
        $squareSettings = $this->settingsService->getCategorySettings('payments')['square'];

        if (!$fromSquare) {
            $this->middlewareService->disconnectAccount($squareSettings['accessToken'], $squareSettings['testMode']);
        }

        $squareSettings['accessToken'] = null;
        $squareSettings['locationId']  = null;
        $squareSettings['devices']     = [];
        $this->settingsService->setSetting('payments', 'square', $squareSettings);
        delete_transient('amelia_square_access_token');

        return true;
    }

    /**
     * Persist a Square Terminal device into Amelia settings (create or update).
     *
     * @param array $deviceCode
     *
     * @return array
     */
    public function saveDevice($deviceCode)
    {
        $squareSettings = $this->settingsService->getCategorySettings('payments')['square'];
        $devices        = $squareSettings['devices'] ?? [];

        $savedDevice = [
            'id'       => $deviceCode['id'] ?? null,
            'name'     => $deviceCode['name'] ?? 'Terminal',
            'code'     => $deviceCode['code'] ?? null,
            'status'   => $deviceCode['status'] ?? 'UNPAIRED',
            'deviceId' => $deviceCode['deviceId'] ?? null,
            'pairBy'   => $deviceCode['pairBy'] ?? null,
            'pairedAt' => $deviceCode['pairedAt'] ?? null,
        ];

        $updated = false;

        foreach ($devices as $index => $device) {
            if (empty($savedDevice['id']) || empty($device['id']) || $device['id'] !== $savedDevice['id']) {
                continue;
            }

            // Keep existing values when the incoming payload omits them (e.g. pairing webhook).
            $devices[$index] = array_merge($device, array_filter($savedDevice, static function ($value) {
                return $value !== null && $value !== '';
            }));
            unset($devices[$index]['locationId']);
            $updated = true;
            break;
        }

        if (!$updated) {
            $devices[] = $savedDevice;
        }

        // A terminal signs out of its previous code when it pairs again, and Square never
        // allows that code to be reused, so the serial belongs to the incoming code alone.
        if (!empty($savedDevice['deviceId'])) {
            foreach ($devices as $index => $device) {
                if (
                    ($device['id'] ?? null) === $savedDevice['id']
                    || empty($device['deviceId'])
                    || $device['deviceId'] !== $savedDevice['deviceId']
                ) {
                    continue;
                }

                $devices[$index] = array_merge(
                    $device,
                    [
                        'status'   => DeviceCodeStatus::EXPIRED,
                        'deviceId' => null,
                        'pairedAt' => null,
                    ]
                );
            }
        }

        $squareSettings['devices'] = array_values($devices);
        $this->settingsService->setSetting('payments', 'square', $squareSettings);

        return $squareSettings['devices'];
    }

    /**
     *
     * @param array $accessToken
     * @return boolean
     *
     * @throws Exception
     */
    public function isAccessTokenExpired($accessToken)
    {
        return DateTimeService::getNowDateTimeObject() >= DateTimeService::getCustomDateTimeObject($accessToken['expires_at']);
    }

    /**
     *
     * @return boolean|null
     *
     * @throws Exception
     */
    public function refreshAccessToken()
    {
        $squareSettings = $this->settingsService->getCategorySettings('payments')['square'];

        if (empty($squareSettings['accessToken']['refresh_token'])) {
            return true;
        }

        $response = $this->middlewareService->refreshAccessToken($squareSettings['accessToken'], $squareSettings['testMode']);

        if ($response) {
            $accessToken = $response['result'];

            set_transient(
                'amelia_square_access_token',
                [
                    'access_token' => $accessToken['decrypted_access_token'],
                    'refresh_token' => $accessToken['decrypted_refresh_token']
                ],
                604800
            );

            unset($accessToken['decrypted_access_token']);
            unset($accessToken['decrypted_refresh_token']);

            $squareSettings['accessToken'] = $accessToken;
            $this->settingsService->setSetting('payments', 'square', $squareSettings);
        }

        return true;
    }

    /**
     *
     * @return string
     *
     * @throws Exception
     */
    public function getAuthUrl(): string
    {
        return $this->middlewareService->getAuthUrl();
    }

    //create method to get country from location by locationId

    /**
     * @throws Exception
     */
    public function getCountryCodeByLocationId($locationId)
    {
        $apiResponse = $this->getApiResponse('getLocationsApi', 'retrieveLocation', [$locationId]);

        if ($apiResponse->isSuccess() && $apiResponse->getResult()) {
            $location = $apiResponse->getResult()->getLocation();
            return $location ? $location->getCountry() : null;
        }

        return null;
    }

    /**
     * @return ApiResponse
     */
    public function registerDomainForApplePay()
    {
        return $this->getApiResponse(
            'getApplePayApi',
            'registerDomain',
            [new RegisterDomainRequest(str_replace(['http://', 'https://'], '', AMELIA_SITE_URL))]
        );
    }

    /**
     * Create a Square Terminal device code for pairing and save it to settings.
     *
     * @param string $name
     *
     * @return array
     * @throws Exception
     */
    public function createDeviceCode($name)
    {
        $squareSettings = $this->settingsService->getCategorySettings('payments')['square'];
        $locationId     = !empty($squareSettings['locationId']) ? $squareSettings['locationId'] : null;
        $deviceName     = trim((string) $name) !== '' ? trim((string) $name) : 'Terminal';

        $deviceCode = new DeviceCode();
        $deviceCode->setProductType(ProductType::TERMINAL_API);
        $deviceCode->setName($deviceName);

        if ($locationId) {
            $deviceCode->setLocationId($locationId);
        }

        $request = new CreateDeviceCodeRequest(uniqid(), $deviceCode);

        $apiResponse = $this->getApiResponse('getDevicesApi', 'createDeviceCode', [$request]);

        if (!$apiResponse->isSuccess() || !$apiResponse->getResult() || !$apiResponse->getResult()->getDeviceCode()) {
            return [
                'error'  => true,
                'message' => $this->getErrorMessage($apiResponse),
            ];
        }

        $mapped = $this->mapDeviceCode($apiResponse->getResult()->getDeviceCode());

        $this->saveDevice($mapped);

        return [
            'error'      => false,
            'deviceCode' => $mapped,
        ];
    }

    /**
     * List Amelia's Square Terminal devices with statuses refreshed from Square.
     *
     * A device code that is missing from Square is reported as unpaired, and a PAIRED
     * code is verified against live Terminal API sessions before it is trusted.
     *
     * @return array
     * @throws Exception
     */
    public function listDeviceCodes()
    {
        $squareSettings = $this->settingsService->getCategorySettings('payments')['square'];
        $savedDevices   = $squareSettings['devices'] ?? [];
        $locationId     = !empty($squareSettings['locationId']) ? $squareSettings['locationId'] : null;

        try {
            $squareDevicesById = [];
            $cursor            = null;

            do {
                $apiResponse = $this->getApiResponse(
                    'getDevicesApi',
                    'listDeviceCodes',
                    [$cursor, $locationId, ProductType::TERMINAL_API, null]
                );

                if (!$apiResponse->isSuccess() || !$apiResponse->getResult()) {
                    return [
                        'error'   => true,
                        'message' => $this->getErrorMessage($apiResponse),
                        'devices' => $savedDevices,
                    ];
                }

                $result = $apiResponse->getResult();

                foreach ($result->getDeviceCodes() ?: [] as $squareDevice) {
                    if ($squareDevice->getId()) {
                        $squareDevicesById[$squareDevice->getId()] = $squareDevice;
                    }
                }

                $cursor = $result->getCursor();
            } while ($cursor);

            $activeSessions = $this->getActiveTerminalApiSessions($locationId);

            $refreshed = [];

            foreach ($savedDevices as $device) {
                if (!empty($device['id']) && isset($squareDevicesById[$device['id']])) {
                    $refreshed[] = $this->applyActiveSessionStatus(
                        $this->mapDeviceCode($squareDevicesById[$device['id']]),
                        $activeSessions
                    );
                    continue;
                }

                $refreshed[] = array_merge($device, ['status' => DeviceCodeStatus::EXPIRED]);
            }

            $refreshed = $this->resolveDeviceOwnership($refreshed, $activeSessions);

            $squareSettings['devices'] = $refreshed;
            $this->settingsService->setSetting('payments', 'square', $squareSettings);

            return [
                'error'   => false,
                'devices' => $refreshed,
            ];
        } catch (Exception $e) {
            return [
                'error'   => true,
                'message' => $e->getMessage(),
                'devices' => $savedDevices,
            ];
        }
    }

    /**
     * A terminal can only be signed into one device code at a time, so a serial claimed by
     * several PAIRED codes keeps the most recently paired one and the rest are expired.
     *
     * Square never lets a device code pair twice, so the newest pairing on a serial is always the
     * code the terminal signed in with last. The pairing time comes from the device code and is
     * current, while sessions are refreshed only about every 15 minutes and can still report the
     * code a terminal used before it lost power and signed in again. The session therefore only
     * breaks a tie when the pairing times cannot tell the codes apart.
     *
     * @param array      $devices
     * @param array|null $activeSessions
     *
     * @return array
     */
    private function resolveDeviceOwnership(array $devices, $activeSessions): array
    {
        $sessionCodeIdByDeviceId = [];

        foreach ((array)$activeSessions as $session) {
            if (!empty($session['deviceId']) && !empty($session['deviceCodeId'])) {
                $sessionCodeIdByDeviceId[$session['deviceId']] = $session['deviceCodeId'];
            }
        }

        $claims = [];

        foreach ($devices as $index => $device) {
            if (
                empty($device['deviceId'])
                || empty($device['status'])
                || $device['status'] !== DeviceCodeStatus::PAIRED
            ) {
                continue;
            }

            $claims[$device['deviceId']][] = $index;
        }

        foreach ($claims as $deviceId => $indexes) {
            if (count($indexes) < 2) {
                continue;
            }

            $sessionCodeId = $sessionCodeIdByDeviceId[$deviceId] ?? null;
            $owner         = null;

            foreach ($indexes as $index) {
                if ($owner === null) {
                    $owner = $index;
                    continue;
                }

                $pairedAt      = $this->getPairedAtTimestamp($devices[$index]);
                $ownerPairedAt = $this->getPairedAtTimestamp($devices[$owner]);

                if (
                    $pairedAt > $ownerPairedAt
                    || (
                        $pairedAt === $ownerPairedAt
                        && !empty($sessionCodeId)
                        && ($devices[$index]['id'] ?? null) === $sessionCodeId
                    )
                ) {
                    $owner = $index;
                }
            }

            foreach ($indexes as $index) {
                if ($index === $owner) {
                    continue;
                }

                $devices[$index] = array_merge(
                    $devices[$index],
                    [
                        'status'   => DeviceCodeStatus::EXPIRED,
                        'deviceId' => null,
                        'pairedAt' => null,
                    ]
                );
            }
        }

        return $devices;
    }

    /**
     * A device code stays PAIRED in Square after the terminal signs out, so a PAIRED code
     * is downgraded when no terminal reports a live Terminal API session for it.
     *
     * A session reports the device code it was opened with, and that code is the only one
     * allowed to own the terminal: a session running on this device's serial under another
     * code means the terminal signed back in with a newer code, and Square never lets the
     * replaced code be used again.
     *
     * @param array      $device
     * @param array|null $activeSessions
     *
     * @return array
     */
    private function applyActiveSessionStatus(array $device, $activeSessions)
    {
        if (
            $activeSessions === null
            || empty($device['status'])
            || $device['status'] !== DeviceCodeStatus::PAIRED
        ) {
            return $device;
        }

        $deviceCodeId   = $device['id'] ?? null;
        $deviceId       = $device['deviceId'] ?? null;
        $serialSessions = [];

        foreach ($activeSessions as $session) {
            if (
                !empty($deviceCodeId)
                && !empty($session['deviceCodeId'])
                && $session['deviceCodeId'] === $deviceCodeId
            ) {
                return $device;
            }

            if (!empty($deviceId) && !empty($session['deviceId']) && $session['deviceId'] === $deviceId) {
                $serialSessions[] = $session;
            }
        }

        // Devices report their status about every 15 minutes, so a freshly paired device is
        // not visible in List Devices yet, and the session it replaced can still be listed.
        if ($this->getPairedAtTimestamp($device) > (time() - 1800)) {
            return $device;
        }

        $supersededBySession = false;

        foreach ($serialSessions as $session) {
            if (empty($session['deviceCodeId'])) {
                return $device;
            }

            $supersededBySession = true;
        }

        return array_merge(
            $device,
            [
                'status'   => $supersededBySession ? DeviceCodeStatus::EXPIRED : DeviceCodeStatus::UNPAIRED,
                'deviceId' => null,
                'pairedAt' => null,
            ]
        );
    }

    /**
     * @param array $device
     *
     * @return int Unix timestamp, or 0 when the device has never reported a pairing time.
     */
    private function getPairedAtTimestamp(array $device)
    {
        $pairedAt   = $device['pairedAt'] ?? null;
        $pairedAtTs = !empty($pairedAt) ? strtotime($pairedAt) : false;

        return $pairedAtTs !== false ? $pairedAtTs : 0;
    }

    /**
     * Collect device code IDs and serials currently signed into Terminal API mode.
     * Returns null when the Devices API is unavailable so callers keep the reported status.
     * Square refreshes this data roughly every 15 minutes, so it is not a live heartbeat.
     *
     * @param string|null $locationId
     *
     * @return array<int, array{deviceCodeId: string|null, deviceId: string|null}>|null
     */
    private function getActiveTerminalApiSessions($locationId)
    {
        try {
            $sessions = [];
            $cursor   = null;
            $fetched  = false;

            do {
                $apiResponse = $this->getApiResponse('getDevicesApi', 'listDevices', [$cursor, null, 100, $locationId]);

                if (!$apiResponse->isSuccess() || !$apiResponse->getResult()) {
                    return $fetched ? $sessions : null;
                }

                $fetched = true;
                $result  = $apiResponse->getResult();

                foreach ($result->getDevices() ?: [] as $squareDevice) {
                    $deviceStatus = $squareDevice->getStatus();

                    if ($deviceStatus && $deviceStatus->getCategory() === DeviceStatusCategory::OFFLINE) {
                        continue;
                    }

                    foreach ($squareDevice->getComponents() ?: [] as $component) {
                        if ($component->getType() !== ComponentComponentType::APPLICATION) {
                            continue;
                        }

                        $appDetails = $component->getApplicationDetails();

                        // device_code_id only records the code used to log in, so an open
                        // session is what session_location reports.
                        if (
                            !$appDetails
                            || $appDetails->getApplicationType() !== ApplicationType::TERMINAL_API
                            || !$appDetails->getSessionLocation()
                        ) {
                            continue;
                        }

                        $attributes = $squareDevice->getAttributes();

                        $sessions[] = [
                            'deviceCodeId' => $appDetails->getDeviceCodeId() ?: null,
                            'deviceId'     => $attributes && $attributes->getManufacturersId()
                                ? $attributes->getManufacturersId()
                                : null,
                        ];
                    }
                }

                $cursor = $result->getCursor();
            } while ($cursor);

            return $sessions;
        } catch (Exception $e) {
            return null;
        }
    }

    /**
     * Create a Terminal checkout linked to a new Square Order for the charge amount.
     *
     * @param string                                      $deviceId
     * @param int                                         $amountCents
     * @param string                                      $referenceId     Amelia payment id (Terminal checkout reference)
     * @param array<int, array{name: string, amount: int}> $lineItems
     * @param string                                      $idempotencyKey  Stable key per logical checkout attempt (caller-owned)
     * @param string                                      $bookingId       Amelia booking id (Order reference); never reuses a prior deposit Order
     *
     * @return array
     * @throws Exception
     */
    public function createTerminalCheckout(
        $deviceId,
        $amountCents,
        $referenceId,
        $lineItems = [],
        $idempotencyKey = '',
        $bookingId = ''
    ) {
        $location = $this->getLocation();
        if (!$location) {
            return [
                'error'   => true,
                'message' => 'Square location is not configured.',
            ];
        }

        if (empty($deviceId)) {
            return [
                'error'   => true,
                'message' => 'Terminal device ID is required.',
            ];
        }

        if ((int)$amountCents <= 0) {
            return [
                'error'   => true,
                'message' => 'Invalid payment amount.',
            ];
        }

        if ($idempotencyKey === '') {
            return [
                'error'   => true,
                'message' => 'Idempotency key is required.',
            ];
        }

        $money = new Money();
        $money->setCurrency($location->getCurrency());
        $money->setAmount((int)$amountCents);

        $orderLineItems = [];
        $lineItemNames  = [];
        $lineItemsTotal = 0;
        foreach ($lineItems as $lineItemData) {
            $lineItemAmount = (int)($lineItemData['amount'] ?? 0);

            $lineItemName = !empty($lineItemData['name'])
                ? (string)$lineItemData['name']
                : ('Amelia - Booking ' . $bookingId);
            $lineItemMoney = new Money();
            $lineItemMoney->setCurrency($location->getCurrency());
            $lineItemMoney->setAmount($lineItemAmount);

            $lineItem = new OrderLineItem(1);
            $lineItem->setName($lineItemName);
            $lineItem->setBasePriceMoney($lineItemMoney);

            $orderLineItems[] = $lineItem;
            $lineItemNames[]  = $lineItemName;
            $lineItemsTotal  += $lineItemAmount;
        }

        if (!$orderLineItems || $lineItemsTotal !== (int)$amountCents) {
            return [
                'error'   => true,
                'message' => 'Terminal checkout line items do not match the charge amount.',
            ];
        }

        $note = implode(', ', $lineItemNames);

        $order = new Order($location->getId());
        $order->setLineItems($orderLineItems);

        if ($bookingId !== '') {
            $order->setReferenceId((string)$bookingId);
        }

        $orderRequest = new CreateOrderRequest();
        $orderRequest->setOrder($order);
        $orderRequest->setIdempotencyKey($idempotencyKey . '_order');

        $orderResponse = $this->getApiResponse('getOrdersApi', 'createOrder', [$orderRequest]);

        if (
            !$orderResponse->isSuccess() ||
            !$orderResponse->getResult() ||
            !$orderResponse->getResult()->getOrder() ||
            !$orderResponse->getResult()->getOrder()->getId()
        ) {
            return [
                'error'   => true,
                'message' => $this->getErrorMessage($orderResponse) ?: 'Unable to create Square order for terminal checkout.',
            ];
        }

        $orderId = $orderResponse->getResult()->getOrder()->getId();

        $deviceOptions = new DeviceCheckoutOptions((string)$deviceId);
        $checkout     = new TerminalCheckout($money, $deviceOptions);
        $checkout->setReferenceId((string)$referenceId);
        $checkout->setOrderId($orderId);

        if ($note !== '') {
            $checkout->setNote($note);
        }

        $request = new CreateTerminalCheckoutRequest(
            (string)$idempotencyKey,
            $checkout
        );

        $apiResponse = $this->getApiResponse('getTerminalApi', 'createTerminalCheckout', [$request]);

        if (!$apiResponse->isSuccess() || !$apiResponse->getResult() || !$apiResponse->getResult()->getCheckout()) {
            return [
                'error'   => true,
                'message' => $this->getErrorMessage($apiResponse),
            ];
        }

        return [
            'error'    => false,
            'checkout' => $this->mapTerminalCheckout($apiResponse->getResult()->getCheckout()),
            'orderId'  => $orderId,
        ];
    }

    /**
     * Retrieve a Terminal checkout by ID.
     *
     * @param string $checkoutId
     *
     * @return array
     * @throws Exception
     */
    public function getTerminalCheckout($checkoutId)
    {
        if (empty($checkoutId)) {
            return [
                'error'   => true,
                'message' => 'Checkout ID is required.',
            ];
        }

        $apiResponse = $this->getApiResponse('getTerminalApi', 'getTerminalCheckout', [(string)$checkoutId]);

        if (!$apiResponse->isSuccess() || !$apiResponse->getResult() || !$apiResponse->getResult()->getCheckout()) {
            return [
                'error'   => true,
                'message' => $this->getErrorMessage($apiResponse),
            ];
        }

        return [
            'error'    => false,
            'checkout' => $this->mapTerminalCheckout($apiResponse->getResult()->getCheckout()),
        ];
    }

    /**
     * IDs of Terminal checkouts waiting on or showing on a device. A device runs one checkout at a time
     * and queues the rest, so any of these is charged before a new checkout sent to the same device.
     *
     * @param string $deviceId
     *
     * @return array|null Checkout IDs, or null when Square could not be queried
     * @throws Exception
     */
    public function getActiveTerminalCheckoutIds($deviceId): ?array
    {
        $checkoutIds = [];

        foreach (['PENDING', 'IN_PROGRESS'] as $status) {
            $filter = new TerminalCheckoutQueryFilter();
            $filter->setDeviceId((string)$deviceId);
            $filter->setStatus($status);

            $query = new TerminalCheckoutQuery();
            $query->setFilter($filter);

            $request = new SearchTerminalCheckoutsRequest();
            $request->setQuery($query);
            $request->setLimit(100);

            $apiResponse = $this->getApiResponse('getTerminalApi', 'searchTerminalCheckouts', [$request]);

            if (!$apiResponse->isSuccess() || !$apiResponse->getResult()) {
                return null;
            }

            foreach ($apiResponse->getResult()->getCheckouts() ?: [] as $checkout) {
                $checkoutIds[] = $checkout->getId();
            }
        }

        return $checkoutIds;
    }

    /**
     * Cancel a Terminal checkout by ID.
     *
     * @param string $checkoutId
     *
     * @return array
     * @throws Exception
     */
    public function cancelTerminalCheckout($checkoutId)
    {
        if (empty($checkoutId)) {
            return [
                'error'   => true,
                'message' => 'Checkout ID is required.',
            ];
        }

        $apiResponse = $this->getApiResponse('getTerminalApi', 'cancelTerminalCheckout', [(string)$checkoutId]);

        if (!$apiResponse->isSuccess() || !$apiResponse->getResult() || !$apiResponse->getResult()->getCheckout()) {
            return [
                'error'   => true,
                'message' => $this->getErrorMessage($apiResponse),
            ];
        }

        return [
            'error'    => false,
            'checkout' => $this->mapTerminalCheckout($apiResponse->getResult()->getCheckout()),
        ];
    }

    /**
     * @param DeviceCode $deviceCode
     *
     * @return array
     */
    private function mapDeviceCode(DeviceCode $deviceCode)
    {
        return [
            'id'       => $deviceCode->getId(),
            'name'     => $deviceCode->getName(),
            'code'     => $deviceCode->getCode(),
            'status'   => $deviceCode->getStatus(),
            'deviceId' => $deviceCode->getDeviceId(),
            'pairBy'   => $deviceCode->getPairBy(),
            'pairedAt' => $deviceCode->getPairedAt(),
        ];
    }

    /**
     * @param TerminalCheckout $checkout
     *
     * @return array
     */
    private function mapTerminalCheckout(TerminalCheckout $checkout)
    {
        $amountMoney = $checkout->getAmountMoney();

        return [
            'id'         => $checkout->getId(),
            'status'     => $checkout->getStatus(),
            'amount'     => $amountMoney ? $amountMoney->getAmount() : null,
            'currency'   => $amountMoney ? $amountMoney->getCurrency() : null,
            'deviceId'   => $checkout->getDeviceOptions() ? $checkout->getDeviceOptions()->getDeviceId() : null,
            'paymentIds' => $checkout->getPaymentIds() ?: [],
            'referenceId' => $checkout->getReferenceId(),
            'cancelReason' => $checkout->getCancelReason(),
        ];
    }
}
