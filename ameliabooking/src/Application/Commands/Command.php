<?php

namespace AmeliaBooking\Application\Commands;

use AmeliaBooking\Application\Common\Exceptions\AccessDeniedException;
use AmeliaBooking\Application\Commands\Booking\Appointment\AddBookingCommand;
use AmeliaBooking\Application\Commands\Booking\Appointment\CancelBookingRemotelyCommand;
use AmeliaBooking\Application\Commands\Booking\Appointment\DeleteBookingRemotelyCommand;
use AmeliaBooking\Application\Commands\Booking\Appointment\SuccessfulBookingCommand;
use AmeliaBooking\Application\Commands\Google\FetchGoogleMiddlewareAccessTokenCommand;
use AmeliaBooking\Application\Commands\Mollie\FetchAccessTokenMollieCommand;
use AmeliaBooking\Application\Commands\Notification\SendUndeliveredNotificationsCommand;
use AmeliaBooking\Application\Commands\Notification\UpdateSMSNotificationHistoryCommand;
use AmeliaBooking\Application\Commands\Outlook\FetchAccessTokenWithAuthCodeOutlookCommand;
use AmeliaBooking\Application\Commands\Outlook\FetchOutlookMiddlewareAccessTokenCommand;
use AmeliaBooking\Application\Commands\Payment\CalculatePaymentAmountCommand;
use AmeliaBooking\Application\Commands\PaymentGateway\RazorpayPaymentNotifyCommand;
use AmeliaBooking\Application\Commands\Review\GetPublicReviewCommand;
use AmeliaBooking\Application\Commands\Review\SubmitPublicReviewCommand;
use AmeliaBooking\Application\Commands\Square\DisconnectFromSquareAccountCommand;
use AmeliaBooking\Application\Commands\Square\FetchAccessTokenSquareCommand;
use AmeliaBooking\Application\Commands\Square\SquareDevicePairedWebhookCommand;
use AmeliaBooking\Application\Commands\Square\SquareRefundWebhookCommand;
use AmeliaBooking\Application\Commands\Square\SquareTerminalCheckoutWebhookCommand;
use AmeliaBooking\Application\Commands\Stripe\FetchAccessTokenStripeCommand;
use AmeliaBooking\Application\Commands\Stripe\StripePaymentWebhookCommand;
use AmeliaBooking\Application\Services\User\UserApplicationService;
use AmeliaBooking\Domain\Entity\Entities;
use AmeliaBooking\Domain\Entity\User\AbstractUser;
use AmeliaBooking\Domain\Common\Exceptions\AuthorizationException;
use AmeliaBooking\Domain\Services\Permissions\PermissionsService;
use AmeliaBooking\Domain\Services\Settings\SettingsService;
use AmeliaBooking\Infrastructure\WP\SettingsService\SettingsStorage;
use AmeliaVendor\Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Class Command
 *
 * @package AmeliaBooking\Application\Commands
 */
abstract class Command
{
    protected $args;

    protected $container;

    private $fields = [];

    public $token;

    private $page;

    private $cabinetType;

    private $permissionService;

    private $userApplicationService;

    private $validApiCall = false;

    /**
     * User resolved by the last authorize() call, so it can be reused without authorizing again
     *
     * @var AbstractUser|null
     */
    private $authorizedUser;

    /**
     * Command constructor.
     *
     * @param $args
     */
    public function __construct($args)
    {
        $this->args = $args;
        if (isset($args['type'])) {
            $this->setField('type', $args['type']);
        }
    }

    /**
     * @return mixed
     */
    public function getArgs()
    {
        return $this->args;
    }

    /**
     * @param mixed $arg Argument to be fetched
     *
     * @return null|mixed
     */
    public function getArg($arg)
    {
        return isset($this->args[$arg]) ? $this->args[$arg] : null;
    }

    /**
     * @param $fieldName
     * @param $fieldValue
     */
    public function setField($fieldName, $fieldValue)
    {
        $this->fields[$fieldName] = $fieldValue;
    }

    /**
     * @param $fieldName
     */
    public function removeField($fieldName)
    {
        unset($this->fields[$fieldName]);
    }

    /**
     * Return a single field
     *
     * @param $fieldName
     *
     * @return mixed|null
     */
    public function getField($fieldName)
    {
        return isset($this->fields[$fieldName]) ? $this->fields[$fieldName] : null;
    }

    /**
     * Return all fields
     *
     * @return array
     */
    public function getFields()
    {
        return $this->fields;
    }

    /**
     * Set Token
     *
     * @param Request $request
     */
    public function setToken($request): void
    {
        $this->token = self::getCabinetToken(
            $request->getHeaderLine('Authorization'),
            $request->getCookieParams()
        );
    }

    /**
     * Cabinet/mobile JWT from a Bearer header or the ameliaToken cookie.
     *
     * @param string               $authorization
     * @param array<string, mixed> $cookies
     * @param SettingsService|null $settingsService
     *
     * @return string|null
     */
    public static function getCabinetToken($authorization = '', $cookies = [], $settingsService = null): ?string
    {
        if ($settingsService === null) {
            /** @var SettingsService $settingsService */
            $settingsService = new SettingsService(new SettingsStorage());
        }

        if (
            $authorization !== '' &&
            ($values = explode(' ', $authorization)) &&
            count($values) === 2 &&
            $values[1] !== '' &&
            strcasecmp($values[0], 'Bearer') === 0 &&
            $settingsService->getSetting('roles', 'enabledHttpAuthorization')
        ) {
            return $values[1];
        }

        if (!empty($cookies['ameliaToken']) && is_string($cookies['ameliaToken'])) {
            return $cookies['ameliaToken'];
        }

        return null;
    }

    /**
     * Return Token
     *
     * @return string|null
     */
    public function getToken()
    {
        return $this->token;
    }

    /**
     * Whether the request that created this command was authenticated with an Amelia API key.
     *
     * @param bool $validApiCall
     */
    public function setValidApiCall($validApiCall): void
    {
        $this->validApiCall = (bool)$validApiCall;
    }

    /**
     * @return bool
     */
    public function isValidApiCall(): bool
    {
        return $this->validApiCall;
    }

    /**
     * Caller of an API-key request (no WP session), as authorized by the command's user service.
     *
     * @return AbstractUser|null Null when the request has a WP session or no valid API key
     *
     * @throws AccessDeniedException
     * @throws AuthorizationException
     */
    public function getApiKeyCaller(): ?AbstractUser
    {
        if (!$this->isValidApiCall() || $this->getPermissionService()->getCurrentUser() !== null) {
            return null;
        }

        return $this->getUserApplicationService()->authorization($this->getToken(), $this->getCabinetType());
    }

    /**
     * Set page
     *
     * @param string $page
     */
    public function setPage($page)
    {
        $this->page = explode('-', $page)[0];

        $this->cabinetType = !empty(explode('-', $page)[1]) ? explode('-', $page)[1] : null;
    }

    /**
     * Return page
     *
     * @return string|null
     */
    public function getPage()
    {
        return $this->page;
    }

    public function isMobilePage(): bool
    {
        return $this->page === 'mobile';
    }

    public function isCabinetOrMobilePage(): bool
    {
        return $this->page === 'cabinet' || $this->page === 'mobile';
    }

    /**
     * @param $request
     * @return bool
     */
    public function validateNonce($request): bool
    {
        if (
            $request->getMethod() === 'POST' &&
            !self::getToken() &&
            !($this instanceof CalculatePaymentAmountCommand) &&
            !($this instanceof AddBookingCommand) &&
            !($this instanceof CancelBookingRemotelyCommand) &&
            !($this instanceof DeleteBookingRemotelyCommand) &&
            !($this instanceof SuccessfulBookingCommand) &&
            !($this instanceof RazorpayPaymentNotifyCommand) &&
            !($this instanceof SquareRefundWebhookCommand) &&
            !($this instanceof SquareDevicePairedWebhookCommand) &&
            !($this instanceof SquareTerminalCheckoutWebhookCommand) &&
            !($this instanceof DisconnectFromSquareAccountCommand) &&
            !($this instanceof FetchAccessTokenWithAuthCodeOutlookCommand) &&
            !($this instanceof FetchGoogleMiddlewareAccessTokenCommand) &&
            !($this instanceof FetchOutlookMiddlewareAccessTokenCommand) &&
            !($this instanceof FetchAccessTokenSquareCommand) &&
            !($this instanceof FetchAccessTokenStripeCommand) &&
            !($this instanceof FetchAccessTokenMollieCommand) &&
            !($this instanceof StripePaymentWebhookCommand) &&
            !($this instanceof UpdateSMSNotificationHistoryCommand) &&
            !($this instanceof GetPublicReviewCommand) &&
            !($this instanceof SubmitPublicReviewCommand)
        ) {
            $queryParams = $request->getQueryParams();
            $nonce = !empty($queryParams['wpAmeliaNonce'])
                ? $queryParams['wpAmeliaNonce']
                : ($queryParams['ameliaNonce'] ?? '');

            return (bool) wp_verify_nonce(
                $nonce,
                'ajax-nonce'
            );
        }

        return true;
    }

    /**
     * Commands listed here are meant to be run from an external cron job, so they are reached with a GET request that
     * carries neither a nonce nor a logged in user. They are protected with a secret key, generated per site and
     * stored in the "activation" settings, that has to be passed as a "cronKey" query parameter.
     *
     * @param $request
     * @return boolean
     */
    public function validateCron($request)
    {
        if (!($this instanceof SendUndeliveredNotificationsCommand)) {
            return true;
        }

        $settingsService = new SettingsService(new SettingsStorage());

        $cronKey = $settingsService->getSetting('activation', 'cronKey');

        if (empty($cronKey)) {
            return false;
        }

        $queryParams = $request->getQueryParams();

        $givenKey = !empty($queryParams['cronKey']) ? $queryParams['cronKey'] : '';

        return is_string($givenKey) && hash_equals((string)$cronKey, $givenKey);
    }

    /**
     * Return cabinet type
     *
     * @return string|null
     */
    public function getCabinetType()
    {
        return $this->cabinetType;
    }

    /**
     * @return PermissionsService
     */
    public function getPermissionService()
    {
        return $this->permissionService;
    }

    /**
     * @param PermissionsService $permissionService
     */
    public function setPermissionService($permissionService)
    {
        $this->permissionService = $permissionService;
    }

    /**
     * @return UserApplicationService
     */
    public function getUserApplicationService()
    {
        return $this->userApplicationService;
    }

    /**
     * @param UserApplicationService $userApplicationService
     */
    public function setUserApplicationService($userApplicationService)
    {
        $this->userApplicationService = $userApplicationService;
    }

    /**
     * Authorize user
     *
     * @return AbstractUser
     * @throws AuthorizationException
     * @throws AccessDeniedException
     */
    public function authorize($type = null): AbstractUser
    {
        if ($type === AbstractUser::USER_ROLE_PROVIDER || $type === AbstractUser::USER_ROLE_CUSTOMER) {
            return $this->authorizeCabinetUser($type);
        }

        if ($this->isCabinetOrMobilePage() && $this->getCabinetType()) {
            return $this->authorizeCabinetUser($this->getCabinetType());
        }

        $this->authorizedUser = $this->getUserApplicationService()->authorization(
            $this->isCabinetOrMobilePage() ? $this->getToken() : null,
            $this->getCabinetType()
        );

        return $this->authorizedUser;
    }

    private function authorizeCabinetUser(string $cabinetType): AbstractUser
    {
        /** @var AbstractUser|null $user */
        $user = $this->getUserApplicationService()->authorization($this->getToken(), $cabinetType);

        if (
            !$user ||
            !in_array(
                $user->getType(),
                [$cabinetType, AbstractUser::USER_ROLE_ADMIN, AbstractUser::USER_ROLE_MANAGER],
                true
            )
        ) {
            throw new AccessDeniedException('You are not allowed');
        }

        $this->authorizedUser = $user;

        return $user;
    }

    /**
     * User resolved by the last authorize() call, null if the command never authorized one
     *
     * @return AbstractUser|null
     */
    public function getAuthorizedUser(): ?AbstractUser
    {
        return $this->authorizedUser;
    }

    /**
     * Authorize provider read permission
     *
     * @param int    $userId
     * @param string $entity
     *
     * @return AbstractUser
     *
     * @throws AuthorizationException
     * @throws AccessDeniedException
     */
    public function authorizeProviderReadPermission(int $userId, string $entity = Entities::EMPLOYEES): AbstractUser
    {
        // if logged in user is not WP admin, WP Amelia manager or WP Amelia provider, try to authorize as non WP Amelia provider
        if (
            !$this->getPermissionService()->currentUserCanRead($entity) ||
            !$this->getPermissionService()->currentUserCanReadOthers($entity)
        ) {
            /** @var AbstractUser $user */
            $user = $this->authorize(Entities::PROVIDER);

            // if authorized as non WP Amelia provider, check if user ID is the same as the requested user ID
            if (
                $user->getType() === AbstractUser::USER_ROLE_PROVIDER &&
                $user->getId()->getValue() !== $userId
            ) {
                throw new AccessDeniedException('You are not allowed');
            }

            return $user;
        }

        return $this->getUserApplicationService()->authorization(null, null);
    }

    /**
     * Authorize provider write permission
     *
     * @param int    $userId
     * @param string $entity
     *
     * @return AbstractUser
     *
     * @throws AuthorizationException
     * @throws AccessDeniedException
     */
    public function authorizeProviderWritePermission(int $userId, string $entity = Entities::EMPLOYEES): AbstractUser
    {
        // if logged in user is not WP admin, WP Amelia manager or WP Amelia provider, try to authorize as non WP Amelia provider
        if (
            !$this->getPermissionService()->currentUserCanWrite($entity) ||
            !$this->getPermissionService()->currentUserCanWriteOthers($entity)
        ) {
            /** @var AbstractUser $user */
            $user = $this->authorize(Entities::PROVIDER);

            // if authorized as non WP Amelia provider, check if user ID is the same as the requested user ID
            if (
                $user->getType() === AbstractUser::USER_ROLE_PROVIDER &&
                $user->getId()->getValue() !== $userId
            ) {
                throw new AccessDeniedException('You are not allowed');
            }

            return $user;
        }

        return $this->getUserApplicationService()->authorization(null, null);
    }

    /**
     * Authorize appointment status write: require write_status capability, or fall
     * through to provider cabinet JWT auth (mobile/employee panel path).
     *
     * @return AbstractUser
     *
     * @throws AuthorizationException
     * @throws AccessDeniedException
     */
    public function authorizeAppointmentStatusWrite(): AbstractUser
    {
        if ($this->getPermissionService()->currentUserCanWriteStatus(Entities::APPOINTMENTS)) {
            return $this->getUserApplicationService()->authorization(
                $this->isCabinetOrMobilePage() ? $this->getToken() : null,
                $this->getCabinetType()
            );
        }

        return $this->authorize(Entities::PROVIDER);
    }
}
