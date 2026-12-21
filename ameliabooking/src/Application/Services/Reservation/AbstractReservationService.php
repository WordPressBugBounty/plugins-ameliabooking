<?php

namespace AmeliaBooking\Application\Services\Reservation;

use AmeliaBooking\Application\Commands\CommandResult;
use AmeliaBooking\Application\Common\Exceptions\AccessDeniedException;
use AmeliaBooking\Application\Services\Bookable\AbstractPackageApplicationService;
use AmeliaBooking\Application\Services\Booking\AppointmentApplicationService;
use AmeliaBooking\Application\Services\Booking\BookingApplicationService;
use AmeliaBooking\Application\Services\Booking\EventApplicationService;
use AmeliaBooking\Application\Services\CustomField\AbstractCustomFieldApplicationService;
use AmeliaBooking\Application\Services\Helper\HelperService;
use AmeliaBooking\Application\Services\Invoice\InvoiceAmountService;
use AmeliaBooking\Application\Services\Payment\PaymentApplicationService;
use AmeliaBooking\Application\Services\User\CustomerApplicationService;
use AmeliaBooking\Domain\Collection\Collection;
use AmeliaBooking\Domain\Entity\CustomField\CustomField;
use AmeliaBooking\Domain\Common\Exceptions\BookingCancellationException;
use AmeliaBooking\Domain\Common\Exceptions\BookingsLimitReachedException;
use AmeliaBooking\Domain\Common\Exceptions\BookingUnavailableException;
use AmeliaBooking\Domain\Common\Exceptions\CouponExpiredException;
use AmeliaBooking\Domain\Common\Exceptions\CouponInvalidException;
use AmeliaBooking\Domain\Common\Exceptions\CouponUnknownException;
use AmeliaBooking\Domain\Common\Exceptions\CustomerBookedException;
use AmeliaBooking\Domain\Common\Exceptions\EventBookingUnavailableException;
use AmeliaBooking\Domain\Common\Exceptions\ForbiddenFileUploadException;
use AmeliaBooking\Domain\Common\Exceptions\InvalidArgumentException;
use AmeliaBooking\Domain\Common\Exceptions\PackageBookingUnavailableException;
use AmeliaBooking\Domain\Entity\Bookable\AbstractBookable;
use AmeliaBooking\Domain\Entity\Bookable\Service\PackageCustomer;
use AmeliaBooking\Domain\Entity\Bookable\Service\PackageCustomerService;
use AmeliaBooking\Domain\Entity\Booking\AbstractCustomerBooking;
use AmeliaBooking\Domain\Entity\Booking\Appointment\Appointment;
use AmeliaBooking\Domain\Entity\Booking\Appointment\CustomerBooking;
use AmeliaBooking\Domain\Entity\Booking\Event\Event;
use AmeliaBooking\Domain\Entity\Booking\Reservation;
use AmeliaBooking\Domain\Entity\Coupon\Coupon;
use AmeliaBooking\Domain\Entity\Entities;
use AmeliaBooking\Domain\Entity\Payment\Payment;
use AmeliaBooking\Domain\Entity\Tax\Tax;
use AmeliaBooking\Domain\Entity\User\AbstractUser;
use AmeliaBooking\Domain\Entity\User\Customer;
use AmeliaBooking\Domain\Factory\Payment\PaymentFactory;
use AmeliaBooking\Domain\Factory\Tax\TaxFactory;
use AmeliaBooking\Domain\Services\Api\BasicApiService;
use AmeliaBooking\Domain\Services\DateTime\DateTimeService;
use AmeliaBooking\Domain\Services\Logger\LoggerInterface;
use AmeliaBooking\Domain\Services\Reservation\ReservationServiceInterface;
use AmeliaBooking\Domain\Services\Settings\SettingsService;
use AmeliaBooking\Domain\ValueObjects\BooleanValueObject;
use AmeliaBooking\Domain\ValueObjects\Json;
use AmeliaBooking\Domain\ValueObjects\Number\Integer\Id;
use AmeliaBooking\Domain\ValueObjects\String\AmountType;
use AmeliaBooking\Domain\ValueObjects\String\BookableType;
use AmeliaBooking\Domain\ValueObjects\String\BookingType;
use AmeliaBooking\Domain\ValueObjects\String\DepositType;
use AmeliaBooking\Domain\ValueObjects\String\Email;
use AmeliaBooking\Domain\ValueObjects\String\Label;
use AmeliaBooking\Domain\ValueObjects\String\Name;
use AmeliaBooking\Domain\ValueObjects\String\PaymentStatus;
use AmeliaBooking\Domain\ValueObjects\String\PaymentType;
use AmeliaBooking\Domain\ValueObjects\String\Phone;
use AmeliaBooking\Domain\ValueObjects\String\Status;
use AmeliaBooking\Domain\ValueObjects\String\Token;
use AmeliaBooking\Infrastructure\Common\Container;
use AmeliaBooking\Infrastructure\Common\Exceptions\NotFoundException;
use AmeliaBooking\Infrastructure\Common\Exceptions\QueryExecutionException;
use AmeliaBooking\Infrastructure\Repository\Booking\Appointment\CustomerBookingRepository;
use AmeliaBooking\Infrastructure\Repository\Bookable\Service\PackageCustomerRepository;
use AmeliaBooking\Infrastructure\Repository\Bookable\Service\PackageCustomerServiceRepository;
use AmeliaBooking\Infrastructure\Repository\Payment\PaymentRepository;
use AmeliaBooking\Infrastructure\Repository\User\CustomerRepository;
use AmeliaBooking\Infrastructure\Repository\User\UserRepository;
use AmeliaBooking\Infrastructure\Services\Mailchimp\AbstractMailchimpService;
use AmeliaBooking\Infrastructure\Services\Recaptcha\AbstractRecaptchaService;
use AmeliaBooking\Infrastructure\WP\EventListeners\Booking\Appointment\BookingAddedEventHandler;
use AmeliaBooking\Infrastructure\WP\Translations\FrontendStrings;
use AmeliaBooking\Infrastructure\WP\Translations\LiteFrontendStrings;
use AmeliaBooking\Infrastructure\WP\Integrations\IvyForms\IvyFormsService;
use AmeliaBooking\Infrastructure\WP\Integrations\PluginInstaller;
use DateTime;
use Exception;
use Throwable;

/**
 * Class AbstractReservationService
 *
 * @package AmeliaBooking\Application\Services\Reservation
 */
abstract class AbstractReservationService implements ReservationServiceInterface
{
    protected $container;

    /**
     * AbstractReservationService constructor.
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
     * @param Reservation $reservation
     *
     * @return void
     * @throws QueryExecutionException
     * @throws InvalidArgumentException
     */
    protected function deleteSingleReservation($reservation)
    {
        if ($reservation->getReservation()) {
            switch ($reservation->getReservation()->getType()->getValue()) {
                case (Entities::APPOINTMENT):
                    if ($reservation->getReservation()->getBookings()->length() === 1) {
                        /** @var AppointmentApplicationService $appointmentApplicationService */
                        $appointmentApplicationService =
                            $this->container->get('application.booking.appointment.service');

                        $appointmentApplicationService->delete($reservation->getReservation());
                    } else {
                        /** @var BookingApplicationService $bookingApplicationService */
                        $bookingApplicationService = $this->container->get('application.booking.booking.service');

                        $bookingApplicationService->delete($reservation->getBooking());
                    }

                    break;

                case (Entities::EVENT):
                    /** @var EventApplicationService $eventApplicationService */
                    $eventApplicationService = $this->container->get('application.booking.event.service');

                    $eventApplicationService->deleteEventBooking($reservation->getBooking());

                    break;
            }
        }
    }

    /**
     * @param Reservation $reservation
     *
     * @throws InvalidArgumentException
     * @throws QueryExecutionException
     */
    public function deleteReservation($reservation)
    {
        $this->deleteSingleReservation($reservation);

        if ($reservation->getRecurring()) {
            foreach ($reservation->getRecurring()->getItems() as $recurringReservation) {
                $this->deleteSingleReservation($recurringReservation);
            }
        }

        if ($reservation->getPackageReservations()) {
            foreach ($reservation->getPackageReservations()->getItems() as $packageReservation) {
                $this->deleteSingleReservation($packageReservation);
            }
        }

        if ($reservation->getPackageCustomerServices()) {
            /** @var AbstractPackageApplicationService $packageApplicationService */
            $packageApplicationService = $this->container->get('application.bookable.package');

            $packageApplicationService->deletePackageCustomer($reservation->getPackageCustomerServices());
        }
    }

    /**
     * @param int|null $newUserId
     * @throws QueryExecutionException
     */
    protected function deleteUserIfNew($newUserId)
    {
        if ($newUserId !== null) {
            /** @var CustomerRepository $customerRepository */
            $customerRepository = $this->container->get('domain.users.customers.repository');

            $customerRepository->delete($newUserId);
        }
    }

    /**
     * Undo everything a request persisted before its payment completed.
     *
     * @param Reservation $reservation
     * @param bool        $save
     *
     * @return void
     *
     * @throws InvalidArgumentException
     * @throws QueryExecutionException
     */
    public function rollbackReservation($reservation, $save): void
    {
        try {
            if ($save) {
                $this->deleteReservation($reservation);
            }
        } catch (Throwable $e) {
            // a reservation that could not be removed is still (partly) there, so the customer it was booked
            // for has to stay with it - deleting the customer now would leave those bookings pointing at a
            // customer that no longer exists, which is worse than the customer record this request created
            $this->container->getLoggerService()->channel(LoggerInterface::CHANNEL_BOOKING)->error(
                'Amelia: new customer cleanup skipped, reservation rollback failed',
                ['exception' => $e->getMessage()]
            );

            throw $e;
        }

        if (
            $reservation->isNewUser() &&
            $reservation->isNewUser()->getValue() &&
            $reservation->getCustomer() &&
            $reservation->getCustomer()->getId() &&
            !$reservation->getBookedBy()
        ) {
            $this->deleteUserIfNew($reservation->getCustomer()->getId()->getValue());
        }

        if ($reservation->getBookedBy()) {
            $this->deleteNewBookerAndAttendee($reservation);
        }
    }

    /**
     * @throws QueryExecutionException
     */
    private function deleteNewBookerAndAttendee(Reservation $reservation): void
    {
        /** @var BooleanValueObject|null $isNewBooker */
        $isNewBooker = $reservation->isNewUser();

        /** @var Id|null $bookerId */
        $bookerId = $reservation->getBookedBy() ? $reservation->getBookedBy()->getId() : null;

        if ($isNewBooker && $isNewBooker->getValue() && $bookerId) {
            $this->deleteUserIfNew($bookerId->getValue());
        }

        /** @var Customer|null $attendee */
        $attendee = $reservation->getCustomer();

        /** @var Id|null $attendeeId */
        $attendeeId = $attendee ? $attendee->getId() : null;

        if ($reservation->isNewAttendee() && $reservation->isNewAttendee()->getValue() && $attendeeId) {
            $this->deleteUserIfNew($attendeeId->getValue());
        }
    }

    /**
     * Undo the reservation unless the payment gateway already captured funds.
     *
     * @param Reservation  $reservation
     * @param bool         $save
     * @param string|null  $paymentTransactionId
     * @param Throwable    $e
     *
     * @return void
     */
    protected function handleReservationRequestThrowable($reservation, $save, $paymentTransactionId, Throwable $e): void
    {
        if (empty($paymentTransactionId)) {
            try {
                $this->rollbackReservation($reservation, $save);
            } catch (Throwable $rollbackError) {
                // the original failure is the one worth reporting, a failing rollback must not mask it
                $this->container->getLoggerService()->channel(LoggerInterface::CHANNEL_BOOKING)->error(
                    'Amelia: reservation rollback failed',
                    ['exception' => $rollbackError->getMessage()]
                );
            }
        } else {
            // the gateway already captured funds, keep the booking for reconciliation
            $this->container->getLoggerService()->channel(LoggerInterface::CHANNEL_BOOKING)->warning(
                'Amelia: booking kept after captured payment',
                [
                    'paymentTransactionId' => $paymentTransactionId,
                    'exception'            => $e->getMessage(),
                ]
            );
        }
    }

    /**
     * @param array       $data
     * @param Reservation $reservation
     * @param bool        $save
     * @param bool        $paymentVerified Server-only: set by callers that already validated reCAPTCHA and
     *                                     then confirmed the payment with the gateway, so re-checking a
     *                                     single-use token could only fail a customer who already paid.
     *                                     Never derive this from the request payload.
     *
     * @return CommandResult
     *
     * @throws ForbiddenFileUploadException
     * @throws InvalidArgumentException
     * @throws QueryExecutionException
     * @throws Exception
     */
    public function processRequest($data, $reservation, $save, $paymentVerified = false): CommandResult
    {
        $result = new CommandResult();

        $type = !empty($data['type']) ? $data['type'] : Entities::APPOINTMENT;

        $recaptchaResult = $paymentVerified === true ? null : $this->validateFrontEndRecaptcha($data);

        if ($recaptchaResult !== null) {
            return $recaptchaResult;
        }

        /** @var PaymentApplicationService $paymentAS */
        $paymentAS = $this->container->get('application.payment.service');

        $paymentTransactionId = null;

        $transfers = [];

        // Everything up to a completed payment has to be undone when the request fails, and a failure
        // that surfaces as a throwable is no exception: without this, a fatal raised while the payment
        // is being processed aborts the request after the appointment, booking and customer have been
        // committed, leaving the slot consumed by a booking that no payment was ever recorded for.
        try {
            $this->processBooking($result, $data, $reservation, $save);

            if ($result->getResult() === CommandResult::RESULT_ERROR) {
                return $result;
            }

            // an appointment booked against a purchased package was paid for with the package, so it has
            // nothing to charge - the flag is set while the booking is processed, once a package service
            // of the booking customer was actually found, and never read off the request: package keys in
            // the payload would otherwise be enough to have any booking skip its payment
            $paymentCompleted =
                ($reservation->isPackageAppointment() && $reservation->isPackageAppointment()->getValue()) ||
                $paymentAS->processPayment(
                    $result,
                    $data['payment'],
                    $reservation,
                    new BookingType($type),
                    $paymentTransactionId,
                    $transfers
                );
        } catch (Throwable $e) {
            $this->handleReservationRequestThrowable($reservation, $save, $paymentTransactionId, $e);

            throw $e;
        }

        if (!$paymentCompleted || $result->getResult() === CommandResult::RESULT_ERROR) {
            // Stripe 3DS returns SUCCESS with requiresAction before capture; keep the reservation until auth completes
            if (
                $result->getResult() === CommandResult::RESULT_ERROR ||
                empty($result->getData()['requiresAction'])
            ) {
                $this->rollbackReservation($reservation, $save);
            }

            return $result;
        }

        /** @var SettingsService $settingsService */
        $settingsService = $this->container->get('domain.settings.service');

        // A gateway that only reserves the booking here has not been paid yet - a Stripe PaymentIntent is created
        // again each time the customer returns to Stripe - so its entry is saved once the payment is confirmed
        // (see PaymentApplicationService::updateAppointmentAndCache), not for every reservation that is released
        if ($save && !empty($data['ivy']) && !$this->isDeferredPaymentGateway($data['payment'])) {
            $bookingIds = [];

            $packageCustomerId = null;

            if ($type === Entities::PACKAGE) {
                /** @var PackageCustomerService $packageCustomerService */
                foreach ($reservation->getPackageCustomerServices()->getItems() as $packageCustomerService) {
                    $packageCustomerId = $packageCustomerService->getPackageCustomer()->getId()->getValue();

                    break;
                }
            } else {
                $bookingIds[] = $reservation->getBooking()->getId()->getValue();

                /** @var Reservation $recurringReservation */
                foreach ($reservation->getRecurring()->getItems() as $recurringReservation) {
                    $bookingIds[] = $recurringReservation->getBooking()->getId()->getValue();
                }
            }

            $this->addIvyFormsEntry($data['ivy'], $type, $bookingIds, $packageCustomerId);
        }

        // Mollie, Barion and Razorpay only reserve the booking here - the customer has not paid yet when this
        // runs, so their payment callback subscribes the customer instead (see
        // PaymentApplicationService::updateAppointmentAndCache)
        if (
            $save &&
            !in_array(
                isset($data['payment']['gateway']) ? $data['payment']['gateway'] : null,
                [PaymentType::MOLLIE, PaymentType::BARION, PaymentType::RAZORPAY],
                true
            ) &&
            $settingsService->isFeatureEnabled('mailchimp') &&
            $this->isMailchimpSubscriptionRequested($data)
        ) {
            /** @var Customer|null $subscriber */
            $subscriber = $reservation->getPayer();

            $customerData = $subscriber ? $subscriber->toArray() : [];

            if (empty($customerData['email']) && !empty($data['bookings'][0]['customer'])) {
                $customerData = $data['bookings'][0]['customer'];
            }

            if (!empty($customerData['email'])) {
                /** @var AbstractMailchimpService $mailchimpService */
                $mailchimpService = $this->container->get('infrastructure.mailchimp.service');

                $mailchimpService->addOrUpdateSubscriber($customerData['email'], $customerData);
            }
        }

        $this->finalize(
            $result,
            $reservation,
            new BookingType($type),
            $this->isCartBooking($data)
        );

        $paymentAS->setPaymentTransactionId(
            !empty($result->getData()['payment']['id']) ? $result->getData()['payment']['id'] : null,
            $paymentTransactionId
        );

        if (!empty($transfers)) {
            $paymentAS->setPaymentsTransfers($transfers);
        }

        return $result;
    }

    /**
     * @param array $data
     *
     * @return bool
     */
    protected function isMailchimpSubscriptionRequested($data)
    {
        return filter_var(
            isset($data['bookings'][0]['customer']['subscribeToMailchimp'])
                ? $data['bookings'][0]['customer']['subscribeToMailchimp']
                : false,
            FILTER_VALIDATE_BOOLEAN,
            FILTER_NULL_ON_FAILURE
        ) === true;
    }

    /**
     * The command handlers normalize this flag in getAppointmentData(), but WooCommerce passes stored item
     * data straight to processBooking() and processRequest(), where a stored "false" or "no" would pass
     * !empty() and book the reservation as a cart.
     *
     * @param array $data
     *
     * @return bool
     */
    protected function isCartBooking($data)
    {
        if (!isset($data['isCart'])) {
            return false;
        }

        return is_string($data['isCart'])
            ? filter_var($data['isCart'], FILTER_VALIDATE_BOOLEAN)
            : !empty($data['isCart']);
    }

    /**
     * @param array $data
     *
     * @return bool
     */
    private function isBackendOrCabinetContext($data)
    {
        /** @var AbstractUser|null $loggedInUser */
        $loggedInUser = $this->container->get('logged.in.user');

        if (
            $loggedInUser &&
            in_array(
                $loggedInUser->getType(),
                [
                    AbstractUser::USER_ROLE_ADMIN,
                    AbstractUser::USER_ROLE_PROVIDER,
                    AbstractUser::USER_ROLE_MANAGER,
                ],
                true
            )
        ) {
            return true;
        }

        if (!empty($data['isCabinetBooking'])) {
            return true;
        }

        if (!empty($data['payment']['isBackendBooking'])) {
            return true;
        }

        return false;
    }

    /**
     * @param array $data
     *
     * @return CommandResult|null
     */
    public function validateFrontEndRecaptcha($data)
    {
        if (
            !empty($data['payment']['gateway']) &&
            in_array($data['payment']['gateway'], ['onSite', 'stripe'], true) &&
            !$this->isBackendOrCabinetContext($data)
        ) {
            /** @var SettingsService $settingsService */
            $settingsService = $this->container->get('domain.settings.service');

            $apiKeysGenerated = $settingsService->getSetting('apiKeys', 'apiKeys');
            /** @var BasicApiService $apiService */
            $apiService = $this->container->get('domain.api.service');
            $isValidAPIRequest = !empty($_SERVER['HTTP_AMELIA']) &&
                $apiService->checkApiKeys($_SERVER['HTTP_AMELIA'], $apiKeysGenerated);

            $googleRecaptchaSettings = $settingsService->getSetting(
                'general',
                'googleRecaptcha'
            );

            if (
                $settingsService->isFeatureEnabled('recaptcha') &&
                $googleRecaptchaSettings['siteKey'] &&
                $googleRecaptchaSettings['secret'] &&
                !$isValidAPIRequest
            ) {
                /** @var AbstractRecaptchaService $recaptchaService */
                $recaptchaService = $this->container->get('infrastructure.recaptcha.service');

                if (!array_key_exists('recaptcha', $data) || !$recaptchaService->verify($data['recaptcha'])) {
                    $result = new CommandResult();
                    $result->setResult(CommandResult::RESULT_ERROR);
                    $result->setData(['recaptchaError' => true]);

                    return $result;
                }
            }
        }

        return null;
    }

    /** @noinspection MoreThanThreeArgumentsInspection */
    /**
     * @param CommandResult $result
     * @param array         $appointmentData
     * @param Reservation   $reservation
     * @param bool          $save
     *
     * @return void
     *
     * @throws InvalidArgumentException
     * @throws QueryExecutionException
     * @throws Exception
     */
    public function processBooking($result, $appointmentData, $reservation, $save): void
    {
        /** @var SettingsService $settingsService */
        $settingsService = $this->container->get('domain.settings.service');

        $attendeeData = null;

        if (!empty($appointmentData['bookings'][0]['attendee'])) {
            if (!$settingsService->isFeatureEnabled('bookingForAnotherPerson')) {
                $result->setResult(CommandResult::RESULT_ERROR);
                $result->setMessage('Booking for another person is not enabled.');
                $result->setData(['bookingForAnotherPersonDisabled' => true]);

                return;
            }

            $attendeeData = $this->getAttendeeRequestData($appointmentData['bookings'][0]['attendee']);

            if ($attendeeData['firstName'] === '' || $attendeeData['lastName'] === '') {
                $result->setResult(CommandResult::RESULT_ERROR);
                $result->setMessage('Attendee first and last name are required.');
                $result->setData(['attendeeNameRequired' => true]);

                return;
            }
        }

        unset(
            $appointmentData['bookings'][0]['attendee'],
            $appointmentData['bookings'][0]['bookedById'],
            $appointmentData['bookings'][0]['bookedBy']
        );

        if (
            !$save &&
            !empty($appointmentData['ivy']) &&
            $settingsService->isFeatureEnabled('ivy') &&
            PluginInstaller::isPluginActive('ivyforms')
        ) {
            try {
                IvyFormsService::validateBeforeSubmit($appointmentData['ivy']);
            } catch (Exception $e) {
                $result->setResult(CommandResult::RESULT_ERROR);
                $result->setData(['message' => LiteFrontendStrings::getBookingStrings()['ivyforms_validation_failed']]);

                return;
            }
        }

        $appointmentData['bookings'][0]['info'] = !empty($appointmentData['bookings'][0]['customer']) ?
            $this->getBookingInfo($appointmentData['bookings'][0]['customer'], $appointmentData) : null;

        if (!empty($appointmentData['bookings'][0]['customer'])) {
            // Fix for customFields being sent as JSON string
            if (
                !empty($appointmentData['bookings'][0]['customer']['customFields']) &&
                !is_array($appointmentData['bookings'][0]['customer']['customFields'])
            ) {
                $appointmentData['bookings'][0]['customer']['customFields'] = null;
            }

            // add customer language from booking info
            $appointmentData['bookings'][0]['customer'] = array_merge(
                $appointmentData['bookings'][0]['customer'],
                empty($appointmentData['bookings'][0]['customer']['translations']) ?
                    ['translations' => json_encode(array('defaultLanguage' => isset($appointmentData['locale']) ? $appointmentData['locale'] : ''))] : [],
                !empty($appointmentData['bookings'][0]['customer']['customFields']) ?
                    ['customFields' => json_encode($appointmentData['bookings'][0]['customer']['customFields'])] : []
            );
        }

        $newUserId = null;
        $isNewCustomer = false;

        /** @var UserRepository $userRepository */
        $userRepository = $this->container->get('domain.users.repository');

        if (!empty($appointmentData['bookings'][0]['customer']['id'])) {
            $existingCustomersIds = $userRepository->getIds(
                ['id' => [(int)$appointmentData['bookings'][0]['customer']['id']]]
            );

            if (!in_array((int)$appointmentData['bookings'][0]['customer']['id'], $existingCustomersIds)) {
                $result->setResult(CommandResult::RESULT_ERROR);
                $result->setData(['message' => 'Unknown User']);

                return;
            }
        }

        $user = null;

        // Create a new user if it doesn't exist. For adding appointment from the front-end.
        if (!$appointmentData['bookings'][0]['customerId'] && !$appointmentData['bookings'][0]['customer']['id']) {
            /** @var CustomerApplicationService $customerAS */
            $customerAS = $this->container->get('application.user.customer.service');

            /** @var Customer $user */
            $user = $customerAS->getNewOrExistingCustomer(
                $appointmentData['bookings'][0]['customer'],
                $result,
                true,
                $save,
                $this->getType()
            );

            if ($user && $user->getTranslations()) {
                $appointmentData['bookings'][0]['customer']['translations'] = $user->getTranslations()->getValue();
            }

            if ($result->getResult() === CommandResult::RESULT_ERROR) {
                return;
            }

            /** @var Id|null $matchedUserId */
            $matchedUserId = $user->getId();
            $isNewCustomer = $matchedUserId === null;

            if ($save && !$user->getId()) {
                if (!($newUserId = $userRepository->add($user))) {
                    $result->setResult(CommandResult::RESULT_ERROR);
                    $result->setData(['emailError' => true]);

                    return;
                }

                $user->setId(new Id($newUserId));
            }

            if ($user->getId()) {
                $appointmentData['bookings'][0]['customerId'] = $user->getId()->getValue();

                $appointmentData['bookings'][0]['customer']['id'] = $user->getId()->getValue();

                if ($user->getType() === AbstractUser::USER_ROLE_CUSTOMER && $user->getStripeConnect()) {
                    $appointmentData['bookings'][0]['customer']['stripeConnect'] = $user->getStripeConnect()->toArray();
                }
            }
        } elseif (!empty($appointmentData['bookings'][0]['customer']['email'])) {
            $user = $userRepository->getByEmail($appointmentData['bookings'][0]['customer']['email']);

            if ($user && $user->getId()) {
                $appointmentData['bookings'][0]['customer']['id'] = $user->getId()->getValue();

                $appointmentData['bookings'][0]['customerId'] = $user->getId()->getValue();
            }
        } else {
            $user = $userRepository->getById(
                $appointmentData['bookings'][0]['customerId'] ?: $appointmentData['bookings'][0]['customer']['id']
            );
        }

        if ($user && $user->getType() === AbstractUser::USER_ROLE_PROVIDER) {
            $result->setResult(CommandResult::RESULT_ERROR);
            $result->setData(['message' => LiteFrontendStrings::getCommonStrings()['error_use_diff_email_or_phone']]);

            return;
        }

        if (!isset($appointmentData['isBackendOrCabinet']) && $user && $user->getStatus() && $user->getStatus()->getValue() === Status::BLOCKED) {
            $result->setResult(CommandResult::RESULT_ERROR);
            $result->setMessage(FrontendStrings::getCommonStrings()['customer_blocked']);
            $result->setData(['customerBlocked' => true]);

            return;
        }

        /** @var AbstractCustomFieldApplicationService $customFieldService */
        $customFieldService = $this->container->get('application.customField.service');

        if (
            $reservation->hasCustomFieldsValidation()->getValue() &&
            !array_key_exists('uploadedCustomFieldFilesInfo', $appointmentData)
        ) {
            $appointmentData['uploadedCustomFieldFilesInfo'] = [];

            if (isset($appointmentData['bookings'][0]['customFields'])) {
                $appointmentData['uploadedCustomFieldFilesInfo'] = $customFieldService->processCustomFields(
                    $appointmentData['bookings'][0]['customFields']
                );
            }
        }

        $resolvedCustomerId = !empty($appointmentData['bookings'][0]['customer']['id'])
            ? (int)$appointmentData['bookings'][0]['customer']['id']
            : null;

        /** @var BookingApplicationService $bookingAS */
        $bookingAS = $this->container->get('application.booking.booking.service');

        $canWriteCustomerProfile =
            $isNewCustomer ||
            $resolvedCustomerId === null ||
            $bookingAS->canUseExistingCustomerData($resolvedCustomerId, $this->getType());

        $bookerBirthday = $appointmentData['bookings'][0]['customer']['birthday'] ?? null;

        $canWriteCustomerCustomFields = $canWriteCustomerProfile;

        $newAttendeeId = null;

        if ($attendeeData !== null && $user instanceof Customer && $this->isAttendeeTheBooker($attendeeData, $user)) {
            $attendeeData = null;
        }

        if ($attendeeData !== null) {
            /** @var Id|null $bookerUserId */
            $bookerUserId = $user ? $user->getId() : null;

            $bookerId = $bookerUserId ? $bookerUserId->getValue() : null;

            if ($save && !$bookerId) {
                $this->deleteUserIfNew($newUserId);

                $result->setResult(CommandResult::RESULT_ERROR);
                $result->setData(['attendeeError' => true]);

                return;
            }

            /** @var CustomerApplicationService $customerAS */
            $customerAS = $this->container->get('application.user.customer.service');

            try {
                $attendee = $customerAS->getNewOrExistingAttendee(
                    array_merge(
                        $attendeeData,
                        [
                            'translations' => json_encode(
                                ['defaultLanguage' => isset($appointmentData['locale']) ? $appointmentData['locale'] : '']
                            ),
                        ]
                    ),
                    $bookerId,
                    $save,
                    $this->getType()
                );
            } catch (Throwable $e) {
                $this->deleteUserIfNew($newUserId);

                throw $e;
            }

            /** @var Status|null $attendeeStatus */
            $attendeeStatus = $attendee->getStatus();

            if (
                !isset($appointmentData['isBackendOrCabinet']) &&
                $attendeeStatus &&
                $attendeeStatus->getValue() === Status::BLOCKED
            ) {
                $this->deleteUserIfNew($newUserId);

                $result->setResult(CommandResult::RESULT_ERROR);
                $result->setMessage(FrontendStrings::getCommonStrings()['customer_blocked']);
                $result->setData(['customerBlocked' => true]);

                return;
            }

            /** @var Id|null $attendeeId */
            $attendeeId = $attendee->getId();

            if ($save && !$attendeeId) {
                try {
                    $newAttendeeId = $userRepository->add($attendee);
                } catch (Throwable $e) {
                    $this->deleteUserIfNew($newUserId);

                    throw $e;
                }

                if (!$newAttendeeId) {
                    $this->deleteUserIfNew($newUserId);

                    $result->setResult(CommandResult::RESULT_ERROR);
                    $result->setData(['attendeeError' => true]);

                    return;
                }

                $attendeeId = new Id($newAttendeeId);

                $attendee->setId($attendeeId);
            }

            $canWriteCustomerCustomFields =
                $newAttendeeId !== null ||
                $attendeeId === null ||
                $canWriteCustomerProfile;

            if ($user instanceof Customer) {
                $reservation->setBookedBy($user);
            }

            $this->setAttendeeBookingData($appointmentData, $attendee, $bookerId);
        } elseif ($user instanceof Customer && $user->getId()) {
            $this->setPackagePurchaseParties($appointmentData, $reservation, $user);
        }

        $customerCustomFields = null;

        if (
            $canWriteCustomerCustomFields &&
            !empty($appointmentData['bookings'][0]['customer']) &&
            !empty($appointmentData['bookings'][0]['customer']['customFields'])
        ) {
            $customerCustomFields = json_decode($appointmentData['bookings'][0]['customer']['customFields'], true);

            if (!array_key_exists('uploadedCustomerCustomFieldFilesInfo', $appointmentData)) {
                $appointmentData['uploadedCustomerCustomFieldFilesInfo'] = $customFieldService->processCustomFields(
                    $customerCustomFields
                );
            }
        }

        if (
            isset($appointmentData['bookings'][0]['customFields']) &&
            is_array($appointmentData['bookings'][0]['customFields'])
        ) {
            $appointmentData['bookings'][0]['customFields'] = json_encode(
                $appointmentData['bookings'][0]['customFields']
            );
        }

        $appointmentData['isCart'] = $this->isCartBooking($appointmentData);

        // set before booking, so that a throwable raised while saving can be rolled back completely -
        // the caught exceptions below clean the new customer up through manageException instead
        $reservation->setIsNewUser(new BooleanValueObject($newUserId !== null));

        $reservation->setIsNewAttendee(new BooleanValueObject($newAttendeeId !== null));

        $newUserIds = array_values(array_filter([$newUserId, $newAttendeeId]));

        try {
            $this->book($appointmentData, $reservation, $save);
        } catch (CustomerBookedException $e) {
            $this->manageException($result, $newUserIds, $e->getMessage(), ['customerAlreadyBooked' => true]);
            return;
        } catch (BookingUnavailableException $e) {
            $this->manageException($result, $newUserIds, $e->getMessage(), ['timeSlotUnavailable' => true]);
            return;
        } catch (PackageBookingUnavailableException $e) {
            $this->manageException($result, $newUserIds, $e->getMessage(), ['packageBookingUnavailable' => true]);
            return;
        } catch (BookingsLimitReachedException $e) {
            $this->manageException($result, $newUserIds, $e->getMessage(), ['bookingsLimitReached' => true]);
            return;
        } catch (EventBookingUnavailableException $e) {
            $this->manageException($result, $newUserIds, $e->getMessage(), ['eventBookingUnavailable' => true]);
            return;
        } catch (CouponUnknownException $e) {
            $this->manageException($result, $newUserIds, $e->getMessage(), ['couponUnknown' => true]);
            return;
        } catch (CouponInvalidException $e) {
            $this->manageException($result, $newUserIds, $e->getMessage(), ['couponInvalid' => true]);
            return;
        } catch (CouponExpiredException $e) {
            $this->manageException($result, $newUserIds, $e->getMessage(), ['couponExpired' => true]);
            return;
        }

        if (
            $save &&
            $canWriteCustomerCustomFields &&
            $customerCustomFields !== null &&
            isset($appointmentData['bookings'][0]['customer']['id'])
        ) {
            $userRepository->updateFieldById(
                $appointmentData['bookings'][0]['customer']['id'],
                json_encode($customerCustomFields),
                'customFields'
            );
        }

        $birthday = $this->normalizeCustomerBirthday($bookerBirthday);

        if ($save && $canWriteCustomerProfile && $resolvedCustomerId && $birthday !== '') {
            $userRepository->updateFieldById($resolvedCustomerId, $birthday, 'birthday');
        }

        $reservation->setLocale(new Label(isset($appointmentData['locale']) ? $appointmentData['locale'] : ''));

        $reservation->setTimezone(new Label(!empty($appointmentData['timeZone']) ? $appointmentData['timeZone'] : ''));

        if (array_key_exists('uploadedCustomFieldFilesInfo', $appointmentData)) {
            $reservation->setUploadedCustomFieldFilesInfo($appointmentData['uploadedCustomFieldFilesInfo']);
        }

        if (array_key_exists('uploadedCustomerCustomFieldFilesInfo', $appointmentData)) {
            $reservation->setUploadedCustomerCustomFieldFilesInfo($appointmentData['uploadedCustomerCustomFieldFilesInfo']);
        }

        if (
            $save &&
            $canWriteCustomerCustomFields &&
            $customerCustomFields &&
            isset($appointmentData['bookings'][0]['customer']['id'])
        ) {
            $userRepository->updateFieldById(
                $appointmentData['bookings'][0]['customer']['id'],
                json_encode($customerCustomFields),
                'customFields'
            );
        }
    }

    /**
     * @param mixed $attendee
     *
     * @return array<string, string|null>
     */
    private function getAttendeeRequestData($attendee): array
    {
        $attendee = is_array($attendee) ? $attendee : [];

        return [
            'firstName'       => !empty($attendee['firstName']) && is_string($attendee['firstName']) ?
                trim(sanitize_text_field($attendee['firstName'])) : '',
            'lastName'        => !empty($attendee['lastName']) && is_string($attendee['lastName']) ?
                trim(sanitize_text_field($attendee['lastName'])) : '',
            'email'           => !empty($attendee['email']) && is_string($attendee['email']) ?
                sanitize_email($attendee['email']) : '',
            'phone'           => !empty($attendee['phone']) && is_string($attendee['phone']) ?
                trim(sanitize_text_field($attendee['phone'])) : '',
            'countryPhoneIso' => !empty($attendee['countryPhoneIso']) && is_string($attendee['countryPhoneIso']) ?
                sanitize_text_field($attendee['countryPhoneIso']) : null,
        ];
    }

    /**
     * @param array<string, string|null> $attendeeData
     */
    private function isAttendeeTheBooker(array $attendeeData, Customer $booker): bool
    {
        /** @var Email|null $bookerEmail */
        $bookerEmail = $booker->getEmail();

        /** @var Phone|null $bookerPhone */
        $bookerPhone = $booker->getPhone();

        $email = strtolower(trim((string)$attendeeData['email']));

        $phone = (string)preg_replace('/\D/', '', (string)$attendeeData['phone']);

        return strtolower(trim((string)$attendeeData['firstName'])) ===
            strtolower(trim((string)$booker->getFirstName()->getValue())) &&
            strtolower(trim((string)$attendeeData['lastName'])) ===
            strtolower(trim((string)$booker->getLastName()->getValue())) &&
            ($email === '' || $email === strtolower(trim((string)($bookerEmail ? $bookerEmail->getValue() : '')))) &&
            ($phone === '' || $phone === preg_replace('/\D/', '', (string)($bookerPhone ? $bookerPhone->getValue() : '')));
    }

    /**
     * @param array<string, mixed> $postedCustomerData
     *
     * @return array<string, mixed>
     */
    private function getAttendeeCustomerData(Customer $attendee, array $postedCustomerData): array
    {
        $attendeeData = $attendee->toArray();

        return [
            'id'              => $attendeeData['id'],
            'type'            => AbstractUser::USER_ROLE_CUSTOMER,
            'firstName'       => $attendeeData['firstName'],
            'lastName'        => $attendeeData['lastName'],
            'email'           => $attendeeData['email'],
            'phone'           => $attendeeData['phone'],
            'countryPhoneIso' => $attendeeData['countryPhoneIso'],
            'externalId'      => $attendeeData['externalId'],
            'status'          => $attendeeData['status'],
            'translations'    => $attendeeData['translations'],
            'customFields'    => $this->getAttendeeCustomFields(
                $attendeeData['customFields'],
                $postedCustomerData['customFields'] ?? null,
                !empty($attendeeData['customFields']) ? $this->getFirstChoiceCustomFieldIds() : []
            ),
        ];
    }

    /**
     * @param mixed $storedCustomFields
     * @param mixed $enteredCustomFields
     * @param int[] $firstChoiceIds
     */
    private function getAttendeeCustomFields($storedCustomFields, $enteredCustomFields, array $firstChoiceIds = []): ?string
    {
        $stored = is_string($storedCustomFields) ? json_decode($storedCustomFields, true) : null;

        $entered = is_string($enteredCustomFields) ? json_decode($enteredCustomFields, true) : null;

        $customFields = is_array($stored) ? $stored : [];

        foreach (is_array($entered) ? $entered : [] as $id => $customField) {
            $storedFilled = isset($customFields[$id]) && !$this->isEmptyCustomFieldValue($customFields[$id]);

            if ($storedFilled && in_array((int)$id, $firstChoiceIds, true)) {
                continue;
            }

            if (!$this->isEmptyCustomFieldValue($customField) || !array_key_exists($id, $customFields)) {
                $customFields[$id] = $customField;
            }
        }

        return $customFields ? (string)json_encode($customFields) : null;
    }

    /**
     * @param mixed $customField
     */
    private function isEmptyCustomFieldValue($customField): bool
    {
        $value = is_array($customField) && array_key_exists('value', $customField) ? $customField['value'] : null;

        return $value === null || $value === '' || $value === [];
    }

    /**
     * @return int[]
     *
     * @throws QueryExecutionException
     */
    private function getFirstChoiceCustomFieldIds(): array
    {
        /** @var AbstractCustomFieldApplicationService $customFieldService */
        $customFieldService = $this->container->get('application.customField.service');

        $ids = [];

        /** @var CustomField $customField */
        foreach ($customFieldService->getAll()->getItems() as $customField) {
            /** @var BooleanValueObject|null $saveFirstChoice */
            $saveFirstChoice = $customField->getSaveFirstChoice();

            if ($saveFirstChoice && $saveFirstChoice->getValue()) {
                $ids[] = $customField->getId()->getValue();
            }
        }

        return $ids;
    }

    /**
     * @param array<string, mixed> $appointmentData
     */
    private function setAttendeeBookingData(array &$appointmentData, Customer $attendee, ?int $bookerId): void
    {
        /** @var Id|null $attendeeId */
        $attendeeId = $attendee->getId();

        $appointmentData['bookings'][0]['bookedById'] = $bookerId;

        $appointmentData['bookings'][0]['customerId'] = $attendeeId ? $attendeeId->getValue() : null;

        $appointmentData['bookings'][0]['customer'] = $this->getAttendeeCustomerData(
            $attendee,
            $appointmentData['bookings'][0]['customer']
        );

        $appointmentData['bookings'][0]['info'] = $this->getBookingInfo(
            $appointmentData['bookings'][0]['customer'],
            $appointmentData
        );
    }

    /**
     * @param int|string|null $customerId
     */
    protected function getReservationPayerId(Reservation $reservation, $customerId): ?int
    {
        /** @var Customer|null $booker */
        $booker = $reservation->getBookedBy();

        if (!$booker) {
            return $customerId ? (int)$customerId : null;
        }

        /** @var Id|null $bookerId */
        $bookerId = $booker->getId();

        return $bookerId ? $bookerId->getValue() : null;
    }

    /**
     * @param array<string, mixed> $appointmentData
     *
     * @throws InvalidArgumentException
     * @throws QueryExecutionException
     */
    private function setPackagePurchaseParties(array &$appointmentData, Reservation $reservation, Customer $user): void
    {
        /** @var PackageCustomer|null $packageCustomer */
        $packageCustomer = $this->getRequestedPackageCustomer($appointmentData['bookings'][0]);

        /** @var Id|null $bookerId */
        $bookerId = $packageCustomer ? $packageCustomer->getBookedById() : null;

        if (!$packageCustomer || !$bookerId) {
            return;
        }

        /** @var UserRepository $userRepository */
        $userRepository = $this->container->get('domain.users.repository');

        $userId = $user->getId()->getValue();

        $attendeeId = $packageCustomer->getCustomerId()->getValue();

        try {
            if ($userId === $bookerId->getValue()) {
                /** @var Customer $attendee */
                $attendee = $userRepository->getById($attendeeId);

                $this->setAttendeeBookingData($appointmentData, $attendee, $userId);

                $reservation->setBookedBy($user);
            } elseif ($userId === $attendeeId) {
                /** @var Customer $booker */
                $booker = $userRepository->getById($bookerId->getValue());

                $appointmentData['bookings'][0]['bookedById'] = $bookerId->getValue();

                $reservation->setBookedBy($booker);
            }
        } catch (NotFoundException $e) {
            return;
        }
    }

    /**
     * @param array<string, mixed> $booking
     *
     * @throws InvalidArgumentException
     * @throws QueryExecutionException
     */
    private function getRequestedPackageCustomer(array $booking): ?PackageCustomer
    {
        if (!empty($booking['packageCustomerService']['id'])) {
            /** @var PackageCustomerServiceRepository $packageCustomerServiceRepository */
            $packageCustomerServiceRepository = $this->container->get('domain.bookable.packageCustomerService.repository');

            /** @var Collection $packageCustomerServices */
            $packageCustomerServices = $packageCustomerServiceRepository->getByCriteria(
                ['ids' => [(int)$booking['packageCustomerService']['id']]]
            );

            /** @var PackageCustomerService $packageCustomerService */
            foreach ($packageCustomerServices->getItems() as $packageCustomerService) {
                return $packageCustomerService->getPackageCustomer();
            }

            return null;
        }

        if (!empty($booking['packageCustomerService']['packageCustomer']['id'])) {
            /** @var PackageCustomerRepository $packageCustomerRepository */
            $packageCustomerRepository = $this->container->get('domain.bookable.packageCustomer.repository');

            try {
                return $packageCustomerRepository->getById(
                    (int)$booking['packageCustomerService']['packageCustomer']['id']
                );
            } catch (NotFoundException $e) {
                return null;
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $customer
     * @param array<string, mixed> $appointmentData
     */
    private function getBookingInfo(array $customer, array $appointmentData): ?string
    {
        $info = json_encode(
            [
                'firstName' => $customer['firstName'],
                'lastName'  => $customer['lastName'],
                'phone'     => !empty($customer['phone']) ? $customer['phone'] : null,
                'locale'    => isset($appointmentData['locale']) ? $appointmentData['locale'] : null,
                'timeZone'  => isset($appointmentData['timeZone']) ? $appointmentData['timeZone'] : null,
                'urlParams' => !empty($appointmentData['urlParams']) ? $appointmentData['urlParams'] : null,
            ]
        );

        return $info !== false ? $info : null;
    }

    /**
     * @param CommandResult $result
     * @param int[]         $newUserIds
     * @param string        $message
     * @param array         $data
     *
     * @return void
     *
     * @throws QueryExecutionException
     */
    private function manageException($result, array $newUserIds, $message, $data): void
    {
        foreach ($newUserIds as $newUserId) {
            $this->deleteUserIfNew($newUserId);
        }

        $result->setResult(CommandResult::RESULT_ERROR);
        $result->setMessage($message);
        $result->setData($data);
    }

    /**
     * @param CommandResult $result
     * @param Reservation   $reservation
     * @param BookingType   $bookingType
     * @param bool          $isCart
     *
     * @throws ForbiddenFileUploadException
     * @throws InvalidArgumentException
     */
    public function finalize($result, $reservation, $bookingType, $isCart): void
    {
        /** @var CustomerApplicationService $customerApplicationService */
        $customerApplicationService = $this->container->get('application.user.customer.service');

        /** @var AbstractUser $loggedInUser */
        $loggedInUser = $this->container->get('logged.in.user');

        $isAdmin = $loggedInUser && $loggedInUser->getType() === AbstractUser::USER_ROLE_ADMIN;

        if (!$isAdmin) {
            $customerApplicationService->setWPUserForCustomer(
                $reservation->getPayer(),
                $reservation->isNewUser()->getValue()
            );
        }

        /** @var Payment|null $payment */
        $payment = null;

        switch ($bookingType->getValue()) {
            case (Entities::APPOINTMENT):
            case (Entities::EVENT):
                $payment = $reservation->getBooking()->getPayments()->length() ?
                    $reservation->getBooking()->getPayments()->getItem(0) : null;

                break;

            case (Entities::PACKAGE):
                /** @var PackageCustomerService $packageCustomerService */
                foreach ($reservation->getPackageCustomerServices()->getItems() as $packageCustomerService) {
                    $payment =
                        $packageCustomerService->getPackageCustomer()->getPayments()
                                               ->getItem($packageCustomerService->getPackageCustomer()->getPayments()->keys()[0]);

                    break;
                }

                break;
        }

        /** @var BooleanValueObject|null $isNewUser */
        $isNewUser = $reservation->isNewUser();
        $isNewUserFlag = $isNewUser ? (bool)$isNewUser->getValue() : false;

        if (!$reservation->getBooking() && $reservation->getPackageReservations()->length() === 0) {
            $result->setResult(CommandResult::RESULT_SUCCESS);
            $result->setMessage('Successfully added booking');
            $result->setData(
                [
                    'type'                     => $bookingType->getValue(),
                    'customer'                 => array_merge(
                        $reservation->getCustomer()->toArray(),
                        [
                            'locale'   => $reservation->getLocale()->getValue(),
                            'timeZone' => $reservation->getTimeZone()->getValue()
                        ]
                    ),
                    $bookingType->getValue()   => null,
                    Entities::BOOKING          => null,
                    'utcTime'                  => [],
                    'appointmentStatusChanged' => false,
                    'packageId'                => $reservation->getBookable()->getId()->getValue(),
                    'isPackageAppointment'     => true,
                    'package'                  => [],
                    'isCart'                   => $isCart,
                    'isNewUser'                => $isNewUserFlag,
                    'recurring'                => [],
                    'bookable'                 => $reservation->getBookable()->toArray(),
                    'paymentId'                => $payment->getId()->getValue(),
                    'packageCustomerId'        => $payment->getPackageCustomerId()->getValue(),
                    'payment'                  => $payment->toArray(),
                    'packageCustomerToken'     => $reservation->getPackageCustomer() && $reservation->getPackageCustomer()->getToken()
                        ? $reservation->getPackageCustomer()->getToken()->getValue() : null,
                    'bookedBy'                 => $this->getBookedByResultData($reservation),
                ]
            );

            return;
        }

        /** @var AbstractCustomFieldApplicationService $customFieldService */
        $customFieldService = $this->container->get('application.customField.service');

        if ($reservation->getBooking() && $reservation->getBooking()->getId()) {
            $customFieldService->saveUploadedFiles(
                $reservation->getBooking()->getId()->getValue(),
                $reservation->getUploadedCustomFieldFilesInfo(),
                '',
                $reservation->getRecurring() && $reservation->getRecurring()->length()
            );
        }

        if ($reservation->getCustomer()) {
            $customFieldService->saveUploadedFiles(
                $reservation->getCustomer()->getId()->getValue(),
                $reservation->getUploadedCustomerCustomFieldFilesInfo(),
                '',
                false
            );
        }

        $recurringReservations = [];

        if ($bookingType->getValue() === Entities::APPOINTMENT) {
            /** @var Reservation $recurringReservation */
            foreach ($reservation->getRecurring()->getItems() as $key => $recurringReservation) {
                $customFieldService->saveUploadedFiles(
                    $recurringReservation->getBooking()->getId()->getValue(),
                    $reservation->getUploadedCustomFieldFilesInfo(),
                    '',
                    $key !== $reservation->getRecurring()->length() - 1
                );

                $recurringReservations[] = $this->getResultData($recurringReservation, $bookingType);
            }
        }

        $packageReservations = [];

        if ($bookingType->getValue() === Entities::PACKAGE) {
            /** @var Reservation $packageReservation */
            foreach ($reservation->getPackageReservations()->getItems() as $key => $packageReservation) {
                $customFieldService->saveUploadedFiles(
                    $packageReservation->getBooking()->getId()->getValue(),
                    $reservation->getUploadedCustomFieldFilesInfo(),
                    '',
                    $key !== $reservation->getPackageReservations()->length() - 1
                );

                $packageReservations[] = $this->getResultData(
                    $packageReservation,
                    new BookingType(Entities::APPOINTMENT)
                );
            }
        }

        $result->setResult(CommandResult::RESULT_SUCCESS);
        $result->setMessage('Successfully added booking');
        $result->setData(
            array_merge(
                $this->getResultData($reservation, $bookingType),
                [
                    'recurring' => $recurringReservations,
                    'package'   => $packageReservations,
                    'packageId' => $packageReservations ? $reservation->getBookable()->getId()->getValue() : null,
                    'isPackageAppointment' => ($reservation->getBooking() && $reservation->getBooking()->getPackageCustomerService() !== null) ||
                                              $reservation->getReservation()->getType()->getValue() === BookableType::PACKAGE,
                    'customer'  => $reservation->getCustomer() ? array_merge(
                        $reservation->getCustomer()->toArray(),
                        [
                            'locale'   => $reservation->getLocale()->getValue(),
                            'timeZone' => $reservation->getTimeZone()->getValue()
                        ]
                    ) : [],
                    'bookable'  => $reservation->getBookable()->toArray(),
                    'paymentId' => $payment ? $payment->getId()->getValue() : null,
                    'packageCustomerId' => $payment && $payment->getPackageCustomerId() ?
                        $payment->getPackageCustomerId()->getValue() : null,
                    'payment'   => $payment ? $payment->toArray() : null,
                    'isCart'    => $isCart,
                    'isNewUser' => $isNewUserFlag,
                    'packageCustomerToken' => $reservation->getPackageCustomer() && $reservation->getPackageCustomer()->getToken()
                        ? $reservation->getPackageCustomer()->getToken()->getValue() : null,
                    'bookedBy'  => $this->getBookedByResultData($reservation),
                ]
            )
        );
    }

    /**
     * @return array<string, mixed>|null
     */
    private function getBookedByResultData(Reservation $reservation): ?array
    {
        return $reservation->getBookedBy() ? array_merge(
            $reservation->getBookedBy()->toArray(),
            [
                'locale'   => $reservation->getLocale()->getValue(),
                'timeZone' => $reservation->getTimeZone()->getValue(),
            ]
        ) : null;
    }

    /**
     * @param Reservation   $reservation
     * @param BookingType   $bookingType
     *
     * @return array
     */
    public function getResultData($reservation, $bookingType)
    {
        return [
            'type'                     => $bookingType->getValue(),
            $bookingType->getValue()   => array_merge(
                $reservation->getReservation()->toArray(),
                [
                    'bookings' => $reservation->getBooking() ? [
                        $reservation->getBooking()->toArray()
                    ] : []
                ]
            ),
            Entities::BOOKING          => $reservation->getBooking() ? $reservation->getBooking()->toArray() : null,
            'utcTime'                  => $reservation->getBooking() ? $this->getBookingPeriods(
                $reservation->getReservation(),
                $reservation->getBooking(),
                $reservation->getBookable()
            ) : [],
            'appointmentStatusChanged' => $reservation->isStatusChanged() ?
                $reservation->isStatusChanged()->getValue() : false,
        ];
    }

    /**
     * @param Json $taxJson
     *
     * @return Tax
     * @throws InvalidArgumentException
     */
    public function getTax($taxJson)
    {
        return $taxJson &&
               ($taxData = json_decode($taxJson->getValue(), true)) &&
               !empty($taxData[0])
            ? TaxFactory::create($taxData[0])
            : null;
    }

    /**
     * @param Tax   $tax
     * @param float $amount
     *
     * @return float
     */
    protected function getTaxAmount($tax, $amount): float
    {
        switch ($tax->getType()->getValue()) {
            case (AmountType::PERCENTAGE):
                return round($amount / 100 * (float)$tax->getAmount()->getValue(), 4);

            case (AmountType::FIXED):
                // A fully discounted amount carries no fixed tax
                return round((float)$amount, 2) > 0 ? (float)$tax->getAmount()->getValue() : 0.0;
        }

        return 0.0;
    }

    /**
     * @param Tax   $tax
     *
     * @return string|int
     */
    protected function getTaxRate($tax)
    {
        /** @var HelperService $helperService */
        $helperService = $this->container->get('application.helper.service');

        switch ($tax->getType()->getValue()) {
            case (AmountType::PERCENTAGE):
                return $tax->getAmount()->getValue() . '%';

            case (AmountType::FIXED):
                return $helperService->getFormattedPrice($tax->getAmount()->getValue());
        }

        return 0;
    }

    /**
     * Coupons loaded from the database have an id. One built from request data does not and must not discount the price.
     */
    protected function getPersistedCoupon(?Coupon $coupon): ?Coupon
    {
        if (!$coupon || !$coupon->getId()) {
            return null;
        }

        return $coupon;
    }

    /**
     * @param Coupon $coupon
     * @param float  $amount
     *
     * @return float
     */
    protected function getCouponDiscountAmount($coupon, $amount)
    {
        return $coupon && $coupon->getDiscount()
            ? round($amount / 100 * (float)$coupon->getDiscount()->getValue(), 4)
            : 0;
    }

    /**
     * @param AbstractCustomerBooking $booking
     * @param AbstractBookable        $bookable
     *
     * @return array
     */
    abstract public function getPaymentAmount($booking, $bookable, $invoice = false): array;

    /** @noinspection MoreThanThreeArgumentsInspection */
    /**
     * @param int|null  $bookingId
     * @param int|null  $packageCustomerId
     * @param array     $paymentData
     * @param float     $amount
     * @param DateTime  $dateTime
     * @param string    $entityType
     *
     * @return Payment
     *
     * @throws InvalidArgumentException
     * @throws QueryExecutionException
     */
    public function addPayment($bookingId, $packageCustomerId, $paymentData, $amount, $dateTime, $entityType): Payment
    {
        /** @var PaymentRepository $paymentRepository */
        $paymentRepository = $this->container->get('domain.payment.repository');

        $paymentStatus = PaymentStatus::PENDING;

        switch ($paymentData['gateway']) {
            case (PaymentType::WC):
                $paymentStatus = $paymentData['status'] ?? PaymentStatus::PENDING;
                break;
            case (PaymentType::MOLLIE):
            case (PaymentType::PAY_PAL):
            case (PaymentType::STRIPE):
            case (PaymentType::RAZORPAY):
            case (PaymentType::BARION):
                $paymentStatus = PaymentStatus::PAID;
                break;
            case (PaymentType::SQUARE):
                // Marked paid only after CreatePayment returns COMPLETED with an allowed source type
                $paymentStatus = PaymentStatus::PENDING;
                break;
        }

        $paymentAmount = $paymentData['gateway'] === PaymentType::ON_SITE ? 0 : $amount;

        if (
            !$amount &&
            $paymentData['gateway'] !== PaymentType::ON_SITE &&
            $paymentData['gateway'] !== PaymentType::WC
        ) {
            $paymentData['gateway'] = PaymentType::ON_SITE;
        }

        if ($paymentData['gateway'] === PaymentType::WC && !empty($paymentData['orderStatus'])) {
            $paymentStatus = $this->getWcStatus(
                $entityType,
                $paymentData['orderStatus'],
                'payment',
                false
            ) ?: $paymentStatus;
        }

        if (!empty($paymentData['deposit'])) {
            // a deposit of 0 collects nothing, so there is no partial payment yet - the whole
            // amount is still due and the payment stays pending
            $paymentStatus = $amount > 0 ? PaymentStatus::PARTIALLY_PAID : PaymentStatus::PENDING;
        }

        if (
            $this->isDeferredPaymentGateway($paymentData)
        ) {
            $paymentStatus = PaymentStatus::PENDING;
        }

        $paymentEntryData = apply_filters(
            'amelia_before_payment',
            [
                'customerBookingId' => $bookingId,
                'packageCustomerId' => $packageCustomerId,
                'amount'            => $paymentAmount,
                'status'            => $amount > 0 || !empty($paymentData['deposit']) ?
                    $paymentStatus : PaymentStatus::PAID,
                'gateway'           => $paymentData['gateway'],
                'dateTime'          => ($paymentData['gateway'] === PaymentType::ON_SITE) ?
                    $dateTime->format('Y-m-d H:i:s') : DateTimeService::getNowDateTimeObject()->format('Y-m-d H:i:s'),
                'gatewayTitle'      => isset($paymentData['gatewayTitle']) ? $paymentData['gatewayTitle'] : '',
                'parentId'          => !empty($paymentData['parentId']) ? $paymentData['parentId'] : null,
                'wcOrderId'         => !empty($paymentData['wcOrderId']) && $paymentData['gateway'] === 'wc' ?
                    $paymentData['wcOrderId'] : null,
                'wcOrderItemId'     => !empty($paymentData['wcOrderItemId']) && $paymentData['gateway'] === 'wc' ?
                    $paymentData['wcOrderItemId'] : null,
                'invoiceNumber'     => !empty($paymentData['invoiceNumber']) ? $paymentData['invoiceNumber'] : null
            ],
            $amount
        );

        if (!empty($paymentData['isBackendBooking'])) {
            $paymentEntryData['actionsCompleted'] = 1;
        }

        /** @var Payment $payment */
        $payment = PaymentFactory::create($paymentEntryData);

        $payment->setEntity(new Name($entityType));

        if (!($payment instanceof Payment)) {
            throw new InvalidArgumentException('Unknown type');
        }

        $paymentId = $paymentRepository->add($payment);

        $payment->setId(new Id($paymentId));

        if (!$payment->getInvoiceNumber() || !$payment->getInvoiceNumber()->getValue()) {
            $paymentNew = $paymentRepository->getById($paymentId);
            if ($payment instanceof Payment) {
                $payment = $paymentNew;
            }
        }

        return $payment;
    }

    /**
     * @param DateTime $bookingStart
     * @param int      $minimumCancelTime
     *
     * @return boolean
     *
     * @throws BookingCancellationException
     */
    public function inspectMinimumCancellationTime($bookingStart, $minimumCancelTime)
    {
        if (
            DateTimeService::getNowDateTimeObject() >=
            DateTimeService::getCustomDateTimeObject(
                $bookingStart->format('Y-m-d H:i:s')
            )->modify("-{$minimumCancelTime} second")
        ) {
            throw new BookingCancellationException(
                FrontendStrings::getCabinetStrings()['booking_cancel_exception']
            );
        }

        return true;
    }

    /** @noinspection MoreThanThreeArgumentsInspection */
    /**
     * @param int    $bookingId
     * @param string $type
     * @param array  $recurring
     * @param bool   $isCart
     * @param bool   $appointmentStatusChanged
     * @param int    $packageId
     * @param array  $customerData
     * @param int    $paymentId
     * @param int    $packageCustomerId
     * @param bool|null $notifyCustomer "Notify the customer(s)" of a package booking made from the admin panel
     *
     * @return CommandResult
     *
     * @throws InvalidArgumentException
     * @throws QueryExecutionException
     */
    public function getSuccessBookingResponse(
        $bookingId,
        $type,
        $recurring,
        $isCart,
        $appointmentStatusChanged,
        $packageId,
        $customerData,
        $paymentId,
        $packageCustomerId,
        $isPackageAppointment,
        $packageBookingFromBackend,
        $notifyCustomer = null
    ): CommandResult {
        $result = new CommandResult();

        /** @var ReservationServiceInterface $reservationService */
        $reservationService = $this->container->get('application.reservation.service')->get($type);

        if ($packageId && (int)$bookingId === 0) {
            $result->setResult(CommandResult::RESULT_SUCCESS);
            $result->setMessage('Successfully get booking');
            $result->setData(
                [
                    'type'                     => Entities::APPOINTMENT,
                    Entities::APPOINTMENT      => null,
                    Entities::BOOKING          => null,
                    'appointmentStatusChanged' => false,
                    'packageId'                => $packageId,
                    'customer'                 => $customerData,
                    'recurring'                => [],
                    'isCart'                   => false,
                    'paymentId'                => $paymentId,
                    'packageCustomerId'        => $packageCustomerId,
                    'isPackageAppointment'     => $isPackageAppointment,
                    'packageBookingFromBackend' => $packageBookingFromBackend
                ]
            );

            $result->setDataInResponse(false);

            return $result;
        }

        /** @var Appointment|Event $reservation */
        $reservation = $reservationService->getReservationByBookingId((int)$bookingId);

        /** @var CustomerBooking $booking */
        $booking = $reservation->getBookings()->getItem(
            (int)$bookingId
        );

        $booking->setChangedStatus(new BooleanValueObject(true));

        $recurringReservations = [];

        $recurring = !empty($recurring) ? $recurring : [];

        foreach ($recurring as $recurringData) {
            /** @var Appointment $recurringReservation */
            $recurringReservation = $reservationService->getReservationByBookingId((int)$recurringData['id']);

            /** @var CustomerBooking $recurringBooking */
            $recurringBooking = $recurringReservation->getBookings()->getItem(
                (int)$recurringData['id']
            );

            $recurringBooking->setChangedStatus(new BooleanValueObject(true));

            $recurringReservations[] = [
                'type'                                       => $recurringReservation->getType()->getValue(),
                $recurringReservation->getType()->getValue() => $recurringReservation->toArray(),
                Entities::BOOKING                            => $recurringBooking->toArray(),
                'appointmentStatusChanged'                   => $recurringData['appointmentStatusChanged'],
            ];
        }

        $result->setResult(CommandResult::RESULT_SUCCESS);
        $result->setMessage('Successfully get booking');
        $result->setData(
            array_merge(
                [
                    'type'                              => $reservation->getType()->getValue(),
                    'isCart'                            => $isCart,
                    $reservation->getType()->getValue() => $reservation->toArray(),
                    Entities::BOOKING                   => $booking->toArray(),
                    'appointmentStatusChanged'          => $appointmentStatusChanged,
                    'paymentId'                         => $paymentId,
                    'packageCustomerId'                 => $packageCustomerId,
                    'isPackageAppointment'              => $isPackageAppointment,
                    'packageBookingFromBackend'         => $packageBookingFromBackend,
                    'notifyCustomer'                    => $notifyCustomer,
                ],
                [
                    'customer'  => $customerData,
                    'packageId' => $packageId,
                    'recurring' => $recurringReservations
                ]
            )
        );

        $result->setDataInResponse(false);

        return $result;
    }

    /**
     * @param CommandResult $result
     *
     * @return void
     * @throws InvalidArgumentException
     * @throws QueryExecutionException
     * @throws NotFoundException
     */
    public function runPostBookingActions($result): void
    {
        if ($result->getResult() === CommandResult::RESULT_SUCCESS) {
            $recurring = [];

            $bookingId = 0;
            $appointmentStatusChanged = false;

            /** @var PaymentRepository $paymentRepository */
            $paymentRepository = $this->container->get('domain.payment.repository');

            if (!empty($result->getData()['paymentId'])) {
                // Claimed in one statement rather than read and then written. A Stripe checkout
                // has several callers racing to run these actions for the same payment - the
                // browser after the Congrats page, the PaymentIntent webhook, and the
                // reconciliation cron - and reading the flag before writing it leaves a window
                // in which two of them both see it unset and both notify the customer.
                if (!$paymentRepository->claimTriggeredActions($result->getData()['paymentId'])) {
                    return;
                }
            }

            switch ($result->getData()['type']) {
                case (Entities::APPOINTMENT):
                    $bookingId = $result->getData()[Entities::BOOKING]['id'];
                    $appointmentStatusChanged = $result->getData()['appointmentStatusChanged'];

                    foreach ($result->getData()['recurring'] as $recurringData) {
                        $recurring[] = [
                            'id'                       => $recurringData[Entities::BOOKING]['id'],
                            'type'                     => $recurringData['type'],
                            'appointmentStatusChanged' => $recurringData['appointmentStatusChanged'],
                        ];
                    }

                    break;

                case (Entities::EVENT):
                    $bookingId = $result->getData()[Entities::BOOKING]['id'];

                    $appointmentStatusChanged = $result->getData()['appointmentStatusChanged'];

                    break;

                case (Entities::PACKAGE):
                    $packageReservations = $result->getData()['package'];

                    foreach ($packageReservations as $index => $packageData) {
                        if ($index > 0) {
                            $recurring[] = [
                                'id'                       => $packageData[Entities::BOOKING]['id'],
                                'type'                     => $packageData['type'],
                                'appointmentStatusChanged' => $packageData['appointmentStatusChanged'],
                            ];
                        } else {
                            $bookingId = $packageData[Entities::BOOKING]['id'];

                            $appointmentStatusChanged = $packageData['appointmentStatusChanged'];
                        }
                    }

                    break;
            }

            /** @var CommandResult $resultData */
            $resultData = $this->getSuccessBookingResponse(
                $bookingId,
                $result->getData()['type'],
                $recurring,
                // Not every caller builds a cart-shaped result: a Stripe finalization arrives from
                // updateAppointmentAndCache(), which has no 'isCart' to report. Absent means "not a
                // cart", which is what the unguarded read already evaluated to - minus the warning
                // it wrote to the log on every Stripe booking.
                !empty($result->getData()['isCart']),
                $appointmentStatusChanged,
                $result->getData()['packageId'],
                $result->getData()['customer'],
                !empty($result->getData()['paymentId']) ? $result->getData()['paymentId'] : null,
                !empty($result->getData()['packageCustomerId']) ?
                    $result->getData()['packageCustomerId'] : null,
                !empty($result->getData()['isPackageAppointment']) ?
                    $result->getData()['isPackageAppointment'] : null,
                !empty($result->getData()['packageBookingFromBackend']) ?
                    $result->getData()['packageBookingFromBackend'] : null,
                $result->getData()['notifyCustomer'] ?? null
            );


            do_action('AmeliaBookingAddedBeforeNotify', $resultData->getData(), $this->container);

            BookingAddedEventHandler::handle(
                $resultData,
                $this->container
            );
        }
    }

    /**
     * @param bool $couponValidation
     * @param bool $customFieldsValidation
     * @param bool $availabilityValidation
     *
     * @return Reservation
     */
    public function getNew($couponValidation, $customFieldsValidation, $availabilityValidation): Reservation
    {
        /** @var Reservation $entity */
        $entity = new Reservation();

        $entity->setCouponValidation(new BooleanValueObject($couponValidation));

        $entity->setCustomFieldsValidation(new BooleanValueObject($customFieldsValidation));

        $entity->setAvailabilityValidation(new BooleanValueObject($availabilityValidation));

        $entity->setIsPackageAppointment(new BooleanValueObject(false));

        return $entity;
    }

    /**
     * @param string $type
     * @param string $orderStatus
     * @param string $statusTarget
     * @param bool   $isUpdate
     *
     * @return mixed
     */
    public function getWcStatus($type, $orderStatus, $statusTarget, $isUpdate)
    {
        /** @var SettingsService $settingsService */
        $settingsService = $this->container->get('domain.settings.service');

        $wcSettings = $settingsService->getSetting('payments', 'wc');

        if (!empty($wcSettings['rules'][$type])) {
            $hasExplicitOrderRule = false;

            foreach ($wcSettings['rules'][$type] as $rule) {
                if ($rule['order'] === $orderStatus) {
                    $hasExplicitOrderRule = true;

                    if (!$isUpdate || !empty($rule['update'])) {
                        return $rule[$statusTarget] !== 'default' ? $rule[$statusTarget] : null;
                    }
                }
            }

            if (
                !$hasExplicitOrderRule &&
                $isUpdate &&
                $statusTarget === 'booking' &&
                in_array($orderStatus, ['on-hold', 'pending', 'completed'], true)
            ) {
                foreach ($wcSettings['rules'][$type] as $rule) {
                    if ($rule['order'] === 'processing' && !empty($rule['update'])) {
                        return $rule[$statusTarget] !== 'default' ? $rule[$statusTarget] : null;
                    }
                }
            }
        }

        return false;
    }

    /**
     * @param CustomerBooking $booking
     *
     * @return void
     * @throws QueryExecutionException
     */
    public function setToken($booking)
    {
        /** @var CustomerBookingRepository $bookingRepository */
        $bookingRepository = $this->container->get('domain.booking.customerBooking.repository');

        $token = $bookingRepository->getToken($booking->getId()->getValue());

        if (!empty($token['token'])) {
            $booking->setToken(new Token($token['token']));
        }
    }

    /**
     * @param Reservation $reservation
     * @param bool        $usePayment
     *
     * @return array
     */
    public function getProvidersPaymentAmount($reservation, $usePayment = true)
    {
        return [];
    }

    /**
     * The payments covered by the amount getReservationPaymentAmount asks the gateway for.
     *
     * A gateway charge may cover several payments at once - the items of a cart, or the first few
     * appointments of a recurring series - and only those may be promoted once the gateway confirms
     * the charge. Payments the charge leaves out have to stay pending even though parentId links
     * them to a charged one, so they cannot be found by that relation.
     *
     * @param Reservation $reservation
     *
     * @return Payment[]
     */
    public function getChargedPayments($reservation): array
    {
        return $this->getReservationPayments($reservation);
    }

    /**
     * The payments of a single reservation, without the ones of the reservations it is charged with.
     *
     * @param Reservation $reservation
     *
     * @return Payment[]
     */
    protected function getReservationPayments($reservation): array
    {
        $booking = $reservation->getBooking();

        if (!$booking || !$booking->getPayments()) {
            return [];
        }

        $payments = [];

        /** @var Payment $payment */
        foreach ($booking->getPayments()->getItems() as $payment) {
            if ($payment->getId()) {
                $payments[] = $payment;
            }
        }

        return $payments;
    }

    /**
     * @param AbstractBookable $bookable
     * @param bool             $applyDeposit
     *
     * @return boolean
     */
    public function applyDeposit($bookable, $applyDeposit)
    {
        // an enabled deposit type of 0 - or with no amount set at all - is still a deposit booking:
        // there is simply nothing to prepay, so its whole amount is left to be paid later and none
        // of it may be charged upfront. This is the same reading the booking form applies (see
        // hasZeroDeposit in v3), and the two have to agree or the customer is charged what the
        // form did not ask for
        $depositPaymentEnabled = $bookable->getDepositPayment() &&
                                 $bookable->getDepositPayment()->getValue() !== DepositType::DISABLED;

        $fullPaymentEnabled =
            $depositPaymentEnabled &&
            $bookable->getFullPayment() &&
            $bookable->getFullPayment()->getValue();

        return $applyDeposit ? $depositPaymentEnabled : $depositPaymentEnabled && !$fullPaymentEnabled;
    }

    /**
     * @param mixed $birthday
     *
     * @return string
     */
    protected function normalizeCustomerBirthday($birthday): string
    {
        if ($birthday instanceof \DateTime) {
            $birthday = $birthday->format('Y-m-d');
        } elseif (is_array($birthday) && !empty($birthday['date'])) {
            $birthday = explode(' ', $birthday['date'])[0];
        }

        if (!is_string($birthday) || $birthday === '') {
            return '';
        }

        $birthday     = substr($birthday, 0, 10);
        $birthdayDate = \DateTime::createFromFormat('Y-m-d', $birthday);

        if (
            !$birthdayDate instanceof \DateTime ||
            $birthdayDate->format('Y-m-d') !== $birthday ||
            $birthdayDate >= new \DateTime('tomorrow')
        ) {
            return '';
        }

        return $birthday;
    }

    /**
     * @param mixed $value
     *
     * @return bool
     */
    public static function parseDepositFlag($value)
    {
        if ($value === null || $value === '') {
            return false;
        }

        $parsed = filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);

        if ($parsed !== null) {
            return $parsed;
        }

        return !empty($value);
    }

    /**
     * @param CustomerBooking|PackageCustomer $booking
     * @param AbstractBookable                $bookable
     * @param array                           $data
     * @param bool                            $invoices
     *
     * @return array
     * @throws InvalidArgumentException
     */
    protected function getCommonPaymentSummary($booking, $bookable, $data, $invoices): array
    {
        $paymentAmountData = $this->getPaymentAmount($booking, $bookable, true);

        $summary[$data['bookingId']] = [
            'bookable'   => $paymentAmountData['bookable'],
            'subtotal'   => $paymentAmountData['subtotal'],
            'discount'   => $paymentAmountData['discount'] + $paymentAmountData['deduction'],
            'wcDiscount' => !empty($data['wcItemCouponValue']) ? $data['wcItemCouponValue'] : 0,
            'tax'        => $paymentAmountData['total_tax'],
            'wcTax'      => !empty($data['wcItemTaxValue']) ? $data['wcItemTaxValue'] : 0,
        ];

        if ($invoices) {
            foreach ($data['secondaryPayments'] as $secondaryPayment) {
                $secondaryPaymentSummary = $this->getPaymentSummary($secondaryPayment, false);

                if (empty($summary[$secondaryPayment['bookingId']])) {
                    $summary[$secondaryPayment['bookingId']] = [
                        'bookable'   => $secondaryPaymentSummary['bookable'],
                        'subtotal'   => $secondaryPaymentSummary['subtotal'],
                        'discount'   => $secondaryPaymentSummary['discount'],
                        'wcDiscount' => $secondaryPaymentSummary['wcDiscount'],
                        'tax'        => $secondaryPaymentSummary['tax'],
                        'wcTax'      => 0,
                    ];
                }

                $summary[$secondaryPayment['bookingId']]['wcTax'] += $secondaryPaymentSummary['wcTax'];
            }
        }

        $result = [
            'bookable'   => 0,
            'subtotal'   => 0,
            'tax'        => 0,
            'wcTax'      => 0,
            'discount'   => 0,
            'wcDiscount' => 0,
        ];

        foreach ($summary as $item) {
            $result['bookable'] += $item['bookable'];
            $result['subtotal'] += $item['subtotal'];
            $result['tax'] += $item['tax'];
            $result['wcTax'] += $item['wcTax'];
            $result['discount'] += $item['discount'];
            $result['wcDiscount'] += $item['wcDiscount'];
        }

        // Finance (Transactions and Invoices) prints these row by row: round them as the invoice does, so
        // that they add up to the amount charged (99.99 with 20% included less 10% is 83.33 - 8.33 + 14.99)
        /** @var InvoiceAmountService $invoiceAmountService */
        $invoiceAmountService = $this->container->get('application.invoice.amount.service');

        $rounded = $invoiceAmountService->getSummary(
            (float)$result['subtotal'],
            (float)$result['discount'],
            (float)$result['tax']
        );

        $result['bookable'] = $rounded['subtotal'] - round($result['subtotal'] - $result['bookable'], 2);
        $result['subtotal'] = $rounded['subtotal'];
        $result['discount'] = $rounded['discount'];
        $result['tax']      = $rounded['tax'];

        return $result;
    }

    /**
     * @param array $data
     *
     * @return void
     * @throws QueryExecutionException
     */
    abstract public function manageTaxes(&$data): void;

    /**
     * @param int $bookingId
     *
     * @return array
     *
     */
    abstract public function deleteBooking($bookingId);

    /**
     * @param array    $ivyData
     * @param string   $type
     * @param int[]    $bookingIds
     * @param int|null $packageCustomerId
     *
     * @return void
     * @throws QueryExecutionException
     */
    public function addIvyFormsEntry(array $ivyData, string $type, array $bookingIds, ?int $packageCustomerId): void
    {
        /** @var SettingsService $settingsService */
        $settingsService = $this->container->get('domain.settings.service');

        if (!$settingsService->isFeatureEnabled('ivy') || !PluginInstaller::isPluginActive('ivyforms')) {
            return;
        }

        $entryId = null;

        try {
            $ivyFormsData = IvyFormsService::addFormEntry($ivyData);

            $entryId = $ivyFormsData['data']['data']['entry']['id'] ?? null;
        } catch (Exception $e) {
        }

        if (empty($entryId)) {
            return;
        }

        switch ($type) {
            case (Entities::APPOINTMENT):
            case (Entities::EVENT):
                /** @var CustomerBookingRepository $customerBookingRepository */
                $customerBookingRepository = $this->container->get('domain.booking.customerBooking.repository');

                foreach ($bookingIds as $bookingId) {
                    $customerBookingRepository->updateFieldById($bookingId, $entryId, 'ivyEntryId');
                }

                break;

            case (Entities::PACKAGE):
                if ($packageCustomerId) {
                    /** @var PackageCustomerRepository $packageCustomerRepository */
                    $packageCustomerRepository = $this->container->get('domain.bookable.packageCustomer.repository');

                    $packageCustomerRepository->updateFieldById($packageCustomerId, $entryId, 'ivyEntryId');
                }

                break;
        }
    }

    /**
     * @param array $paymentData
     *
     * @return bool
     */
    protected function isDeferredPaymentGateway($paymentData)
    {
        if (empty($paymentData['gateway'])) {
            return false;
        }

        return in_array($paymentData['gateway'], [PaymentType::MOLLIE, PaymentType::BARION, PaymentType::RAZORPAY], true) ||
            (
                $paymentData['gateway'] === PaymentType::STRIPE &&
                !empty($paymentData['data']['createPaymentIntent'])
            );
    }

    /**
     * @param int $bookingId
     *
     * @return CustomerBooking|PackageCustomer
     *
     */
    public function getBooking($bookingId)
    {
        /** @var CustomerBookingRepository $bookingRepository */
        $bookingRepository = $this->container->get('domain.booking.customerBooking.repository');

        return $bookingRepository->getById((int)$bookingId);
    }

    /**
     * @param Reservation $reservation
     *
     * @return array
     */
    abstract public function getReservationPaymentSummary($reservation): array;

    /**
     * @param CustomerBooking  $booking
     * @param AbstractBookable $bookable
     *
     * @return array
     * @throws QueryExecutionException
     * @throws InvalidArgumentException
     */
    protected function getCommonBookingPaymentSummary($booking, $bookable): array
    {
        $amountData = $this->getPaymentAmount($booking, $bookable, true);

        /** @var PaymentApplicationService $paymentAS */
        $paymentAS = $this->container->get('application.payment.service');

        $wcTax = 0;
        $wcDiscount = 0;
        $paid = 0;

        /** @var Payment $payment */
        foreach ($booking->getPayments()->getItems() as $payment) {
            if ($payment->getStatus()->getValue() === 'paid' || $payment->getStatus()->getValue() === 'partiallyPaid') {
                $paid += $payment->getAmount()->getValue();
            }

            $paymentItem = $payment->toArray();

            $paymentAS->addWcFields($paymentItem);

            $wcTax += !empty($paymentItem['wcItemTaxValue']) ? $paymentItem['wcItemTaxValue'] : 0;

            $wcDiscount += !empty($paymentItem['wcItemCouponValue']) ? $paymentItem['wcItemCouponValue'] : 0;
        }

        return [
            'subtotal'   => $amountData['subtotal'],
            'bookable'   => $amountData['bookable'],
            'discount'   => $amountData['discount'] + $amountData['deduction'],
            'tax'        => $amountData['total_tax'],
            'wcTax'      => $wcTax,
            'wcDiscount' => $wcDiscount,
            'paid'       => $paid,
        ];
    }
}
