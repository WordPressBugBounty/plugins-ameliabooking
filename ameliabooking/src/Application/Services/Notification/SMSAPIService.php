<?php

/**
 * @copyright © Melograno Ventures. All rights reserved.
 * @licence   See LICENCE.md for license details.
 */

namespace AmeliaBooking\Application\Services\Notification;

use AmeliaBooking\Application\Services\Placeholder\PlaceholderService;
use AmeliaBooking\Domain\Services\DateTime\DateTimeService;
use AmeliaBooking\Domain\Services\Logger\LoggerInterface;
use AmeliaBooking\Domain\Services\Settings\SettingsService;
use AmeliaBooking\Domain\ValueObjects\String\NotificationSendTo;
use AmeliaBooking\Infrastructure\Common\Container;
use AmeliaBooking\Infrastructure\Common\Exceptions\NotFoundException;
use AmeliaBooking\Infrastructure\Common\Exceptions\QueryExecutionException;
use AmeliaBooking\Infrastructure\Repository\Notification\NotificationSMSHistoryRepository;
use AmeliaVendor\PHPMailer\PHPMailer\Exception;
use Interop\Container\Exception\ContainerException;
use AmeliaBooking\Infrastructure\WP\WPMenu\PageSlugService;

/**
 * Class SMSAPIService
 *
 * @package AmeliaBooking\Application\Services\Notification
 */
class SMSAPIService
{
    /** @var string */
    public const STATUS_STRING_OK = 'OK';

    /** @var string */
    public const STATUS_STRING_ERROR = 'ERROR';

    /** @var Container */
    private $container;

    /**
     * ProviderApplicationService constructor.
     *
     * @param Container $container
     *
     * @throws \InvalidArgumentException
     */
    public function __construct(Container $container)
    {
        $this->container = $container;
    }

    /**
     * @param mixed $response
     */
    public static function isSuccessful($response): bool
    {
        return is_object($response)
            && isset($response->status)
            && $response->status === self::STATUS_STRING_OK;
    }

    /**
     * @param mixed $response
     */
    public static function hasMessage($response): bool
    {
        return is_object($response)
            && isset($response->message)
            && is_object($response->message)
            && isset($response->message->status);
    }

    /**
     * @param string     $route
     * @param bool       $authorize
     * @param mixed|null $data
     */
    public function sendRequest($route, $authorize, $data = null): object
    {
        $ch = curl_init(AMELIA_SMS_API_URL . $route);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 20);

        // If there is data, request will be POST request, otherwise it will be GET
        if ($data) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $data);
        }

        /** @var SettingsService $settingsService */
        $settingsService = $this->container->get('domain.settings.service');

        // If authorization is needed, send token to the request header
        if ($authorize) {
            $authorization = 'Authorization: Bearer ' . $settingsService->getSetting('notifications', 'smsApiToken');

            curl_setopt($ch, CURLOPT_HTTPHEADER, [$authorization]);
        }

        $response  = curl_exec($ch);
        $curlErrno = curl_errno($ch);
        $curlError = $curlErrno ? curl_error($ch) : '';
        $httpCode  = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);

        return $this->processSmsApiResponse(
            $response,
            $httpCode,
            $curlErrno,
            $curlError,
            (string) $route,
            (bool) $authorize
        );
    }

    /**
     * @param $data
     */
    public function signUp($data): object
    {
        $route = 'auth/signup';

        $response = $this->sendRequest($route, false, $data);

        if (self::isSuccessful($response) && isset($response->token)) {
            $this->authorizeUser($response->token);
        }

        return $response;
    }

    /**
     * @param $data
     */
    public function signIn($data): object
    {
        $route = 'auth/signin';

        $response = $this->sendRequest($route, false, $data);

        if (self::isSuccessful($response) && isset($response->token)) {
            $this->authorizeUser($response->token);
        }

        return $response;
    }

    /**
     * @return mixed
     */
    public function getUserInfo()
    {
        $route = 'auth/info';

        return $this->sendRequest($route, true);
    }

    /**
     * @param $data
     *
     * @return mixed
     */
    public function forgotPassword($data)
    {
        $route = 'auth/password/forgot';

        // TODO: Redesign - Remove "redesign" from the URL
        $data['redirectUrl'] = PageSlugService::url('wpamelia-notifications', '', ['activeTab' => 'sms']);

        return $this->sendRequest($route, false, $data);
    }

    /**
     * @param $data
     *
     * @return mixed
     */
    public function resetPassword($data)
    {
        $route = 'auth/password/reset';

        return $this->sendRequest($route, false, $data);
    }

    /**
     * Ask whether a reset link can still be redeemed, without redeeming it.
     *
     * @param $data
     *
     * @return mixed
     */
    public function checkResetToken($data)
    {
        $route = 'auth/password/reset/check';

        return $this->sendRequest($route, false, $data);
    }

    /**
     * @param $data
     *
     * @return mixed
     */
    public function changePassword($data)
    {
        $route = '/auth/password/change';

        return $this->sendRequest($route, true, $data);
    }

    /**
     * @param $data
     *
     * @return mixed
     */
    public function getCountryPriceList($data)
    {
        $route = '/sms/prices/' . strtoupper($data['selectedCountry']);

        return $this->sendRequest($route, true);
    }

    /**
     * @param $data
     *
     * @return mixed
     *
     * @throws QueryExecutionException
     * @throws ContainerException
     * @throws NotFoundException
     * @throws \Exception
     */
    public function testNotification($data)
    {
        $route = '/sms/send';

        /** @var SettingsService $settingsService */
        $settingsService = $this->container->get('domain.settings.service');

        /** @var EmailNotificationService $notificationService */
        $notificationService = $this->container->get('application.emailNotification.service');

        /** @var PlaceholderService $placeholderService */
        $placeholderService = $this->container->get("application.placeholder.{$data['type']}.service");

        /** @var NotificationSMSHistoryRepository $notificationsSMSHistoryRepo */
        $notificationsSMSHistoryRepo = $this->container->get('domain.notificationSMSHistory.repository');

        $appointmentsSettings = $settingsService->getCategorySettings('appointments');

        $notification = $notificationService->getById($data['notificationTemplate']);

        $dummyData = $placeholderService->getPlaceholdersDummyData('sms');

        $isForCustomer = $notification->getSendTo()->getValue() === NotificationSendTo::CUSTOMER;

        $placeholderStringRec  = 'recurring' . 'Placeholders' . ($isForCustomer ? 'Customer' : '') . 'Sms';
        $placeholderStringPack = 'package' . 'Placeholders' . ($isForCustomer ? 'Customer' : '') . 'Sms';

        $dummyData['recurring_appointments_details'] = $placeholderService->applyPlaceholders($appointmentsSettings[$placeholderStringRec], $dummyData);
        $dummyData['package_appointments_details']   =  $placeholderService->applyPlaceholders($appointmentsSettings[$placeholderStringPack], $dummyData);


        $body = $placeholderService->applyPlaceholders(
            $notification->getContent()->getValue(),
            $dummyData
        );

        $alphaSenderId = $settingsService->getSetting('notifications', 'smsAlphaSenderId');

        $historyId = $notificationsSMSHistoryRepo->add(
            [
                'notificationId'    => $notification->getId()->getValue(),
                'userId'            => null,
                'appointmentId'     => null,
                'eventId'           => null,
                'packageCustomerId' => null,
                'text'              => $body,
                'phone'             => $data['recipientPhone'],
                'alphaSenderId'     => $alphaSenderId
            ]
        );

        $data = [
            'to'   => $data['recipientPhone'],
            'from' => $alphaSenderId,
            'body' => $body,
            'callbackUrl' => AMELIA_ACTION_URL . '/notifications/sms/history/' . $historyId
        ];

        $apiResponse = $this->sendRequest($route, true, $data);

        if (self::isSuccessful($apiResponse) && self::hasMessage($apiResponse)) {
            $notificationsSMSHistoryRepo->update(
                $historyId,
                [
                    'logId'    => $apiResponse->message->logId ?? null,
                    'status'   => $apiResponse->message->status,
                    'price'    => $apiResponse->message->price ?? null,
                    'dateTime' => DateTimeService::getNowDateTimeInUtc(),
                    'segments' => $apiResponse->message->segments ?? null,
                ]
            );
        }

        return $apiResponse;
    }

    /**
     * @param $to
     * @param $body
     * @param $callbackUrl
     *
     * @return mixed
     */
    public function send($to, $body, $callbackUrl)
    {
        $route = '/sms/send';

        /** @var SettingsService $settingsService */
        $settingsService = $this->container->get('domain.settings.service');

        $data = [
            'to'          => $to,
            'from'        => $settingsService->getSetting('notifications', 'smsAlphaSenderId'),
            'body'        => $body,
            'callbackUrl' => $callbackUrl
        ];

        return $this->sendRequest($route, true, $data);
    }

    /**
     * @param $data
     *
     * @return mixed
     */
    public function refreshSMSHistory($data)
    {
        $route = "/sms/refresh/{$data['logId']}";

        return $this->sendRequest($route, true);
    }

    /**
     * @param $data
     *
     * @return mixed
     */
    public function paymentCheckout($data)
    {
        $route = '/payment/checkout';

        // TODO: Redesign - Remove "redesign" from the URL
        $data['redirectUrl'] = PageSlugService::url('wpamelia-notifications', '', ['activeTab' => 'sms']);

        return $this->sendRequest($route, true, $data);
    }

    /**
     * @param $data
     *
     * @return mixed
     */
    public function paymentComplete($data)
    {
        $route = '/payment/complete';

        return $this->sendRequest($route, true, $data);
    }

    /**
     * @param $data
     *
     * @return mixed
     */
    public function getPaymentHistory($data)
    {
        $route = '/payment/history';

        return $this->sendRequest($route, true, $data);
    }

    /**
     * @param string|false $rawBody
     */
    protected function processSmsApiResponse(
        $rawBody,
        int $httpCode,
        int $curlErrno,
        string $curlError,
        string $route,
        bool $authorizedRequest
    ): object {
        if ($curlErrno) {
            $this->logSmsApiTransportError($route, $curlErrno, $curlError);

            return $this->createErrorResponse(
                [
                    $curlErrno,
                    curl_strerror($curlErrno) ?: '',
                    $curlError,
                ]
            );
        }

        $decoded = is_string($rawBody) ? json_decode($rawBody) : null;

        if ($authorizedRequest && $this->isAuthenticationFailureHttpCode($httpCode)) {
            $this->clearSmsAuthorization($route, $httpCode);
        }

        if (is_object($decoded)) {
            return $decoded;
        }

        return $this->createErrorResponse();
    }

    protected function isAuthenticationFailureHttpCode(int $httpCode): bool
    {
        return $httpCode === 401 || $httpCode === 403;
    }

    /**
     * @param array<int, mixed>|null $error
     */
    protected function createErrorResponse(?array $error = null): object
    {
        $response = (object) [
            'status' => self::STATUS_STRING_ERROR,
        ];

        if ($error !== null) {
            $response->error = $error;
        }

        return $response;
    }

    protected function logSmsApiTransportError(string $route, int $curlErrno, string $curlError): void
    {
        $this->container->getLoggerService()->channel(LoggerInterface::CHANNEL_NOTIFICATION)->warning(
            'SMS API transport error',
            [
                'route'     => $route,
                'curlErrno' => $curlErrno,
                'curlError' => $curlError,
            ]
        );
    }

    protected function clearSmsAuthorization(string $route, int $httpCode): void
    {
        /** @var SettingsService $settingsService */
        $settingsService = $this->container->get('domain.settings.service');

        $settingsService->setSetting('notifications', 'smsSignedIn', false);
        $settingsService->setSetting('notifications', 'smsApiToken', '');

        $this->container->getLoggerService()->channel(LoggerInterface::CHANNEL_NOTIFICATION)->warning(
            'SMS API authentication cleared after explicit auth failure',
            [
                'route'    => $route,
                'httpCode' => $httpCode,
            ]
        );
    }

    /**
     * @param $token
     */
    private function authorizeUser($token): void
    {
        /** @var SettingsService $settingsService */
        $settingsService = $this->container->get('domain.settings.service');

        $settingsService->setSetting('notifications', 'smsSignedIn', true);

        $settingsService->setSetting('notifications', 'smsApiToken', $token);
    }
}
