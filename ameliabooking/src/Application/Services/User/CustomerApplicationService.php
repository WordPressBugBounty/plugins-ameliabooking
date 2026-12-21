<?php

namespace AmeliaBooking\Application\Services\User;

use AmeliaBooking\Application\Commands\CommandResult;
use AmeliaBooking\Application\Services\Booking\BookingApplicationService;
use AmeliaBooking\Application\Services\Booking\EventApplicationService;
use AmeliaBooking\Application\Services\Payment\PaymentApplicationService;
use AmeliaBooking\Domain\Collection\Collection;
use AmeliaBooking\Domain\Common\Exceptions\InvalidArgumentException;
use AmeliaBooking\Domain\Entity\Bookable\Service\PackageCustomer;
use AmeliaBooking\Domain\Entity\Booking\AbstractBooking;
use AmeliaBooking\Domain\Entity\Booking\AbstractCustomerBooking;
use AmeliaBooking\Domain\Entity\Booking\Appointment\Appointment;
use AmeliaBooking\Domain\Entity\Booking\Appointment\CustomerBooking;
use AmeliaBooking\Domain\Entity\Booking\Event\Event;
use AmeliaBooking\Domain\Entity\Entities;
use AmeliaBooking\Domain\Entity\Payment\Payment;
use AmeliaBooking\Domain\Entity\User\AbstractUser;
use AmeliaBooking\Domain\Entity\User\Customer;
use AmeliaBooking\Domain\Factory\User\UserFactory;
use AmeliaBooking\Domain\Services\Settings\SettingsService;
use AmeliaBooking\Domain\ValueObjects\Number\Integer\Id;
use AmeliaBooking\Domain\ValueObjects\String\Email;
use AmeliaBooking\Domain\ValueObjects\String\Name;
use AmeliaBooking\Domain\ValueObjects\String\Phone;
use AmeliaBooking\Infrastructure\Common\Container;
use AmeliaBooking\Infrastructure\Common\Exceptions\NotFoundException;
use AmeliaBooking\Infrastructure\Common\Exceptions\QueryExecutionException;
use AmeliaBooking\Infrastructure\Repository\Bookable\Service\PackageCustomerRepository;
use AmeliaBooking\Infrastructure\Repository\Bookable\Service\PackageCustomerServiceRepository;
use AmeliaBooking\Infrastructure\Repository\Booking\Appointment\AppointmentRepository;
use AmeliaBooking\Infrastructure\Repository\Booking\Appointment\CustomerBookingRepository;
use AmeliaBooking\Infrastructure\Repository\Booking\Event\CustomerBookingEventPeriodRepository;
use AmeliaBooking\Infrastructure\Repository\Booking\Event\EventRepository;
use AmeliaBooking\Infrastructure\Repository\Payment\PaymentRepository;
use AmeliaBooking\Infrastructure\Repository\User\CustomerRepository;
use AmeliaBooking\Infrastructure\Repository\User\UserRepository;
use AmeliaBooking\Infrastructure\Services\Mailchimp\AbstractMailchimpService;
use AmeliaBooking\Infrastructure\WP\UserRoles\SuperAdminRoleService;
use Exception;
use Slim\Exception\ContainerValueNotFoundException;

/**
 * Class CustomerApplicationService
 *
 * @package AmeliaBooking\Application\Services\User
 */
class CustomerApplicationService extends UserApplicationService
{
    private Container $container;

    /**
     * @throws \InvalidArgumentException
     */
    public function __construct(Container $container)
    {
        parent::__construct($container);
        $this->container = $container;
    }

    /**
     * @param array             $fields
     * @param AbstractUser|null $currentUser Caller; defaults to the logged-in WP user
     *
     * @return CommandResult
     * @throws InvalidArgumentException
     * @throws QueryExecutionException
     */
    public function createCustomer($fields, ?AbstractUser $currentUser = null): CommandResult
    {
        $result = new CommandResult();

        /** @var UserApplicationService $userAS */
        $userAS = $this->container->get('application.user.service');

        $fields['type'] = Entities::CUSTOMER;

        if ($currentUser === null) {
            /** @var AbstractUser|null $currentUser */
            $currentUser = $this->container->get('logged.in.user');
        }

        // Linking to an existing WP user is admin/manager only. A provider-cabinet
        // token can add customers, but must not attach them to someone else's account.
        if (
            !empty($fields['externalId']) &&
            (int)$fields['externalId'] !== 0 &&
            !$userAS->isAdminOrManager($currentUser)
        ) {
            $result->setResult(CommandResult::RESULT_ERROR);
            $result->setMessage('Could not create user.');

            return $result;
        }

        if (!empty($fields['externalId']) && $userAS->isWpUserLinkedToAnotherUser((int)$fields['externalId'])) {
            $result->setResult(CommandResult::RESULT_CONFLICT);
            $result->setMessage('This WordPress user is already linked to another Amelia user.');
            $result->setData([]);

            return $result;
        }

        if (!empty($fields['externalId']) && !$userAS->isRoleForExternalIdAllowed((int)$fields['externalId'], Entities::CUSTOMER)) {
            $result->setResult(CommandResult::RESULT_ERROR);
            $result->setMessage('Could not create user.');

            return $result;
        }

        /** @var Customer $user */
        $user = UserFactory::create($fields);

        /** @var UserRepository $userRepository */
        $userRepository = $this->container->get('domain.users.repository');

        if ($oldUser = $userRepository->getByEmail($user->getEmail()->getValue())) {
            $result->setResult(CommandResult::RESULT_CONFLICT);
            $result->setMessage('Email already exist.');
            $result->setData(['emailError' => true]);

            return $result;
        }

        if (
            $userAS->isWpUserMatchLinkedToAnotherUser(
                isset($fields['externalId']) ? $fields['externalId'] : null,
                $user->getEmail()->getValue(),
                $currentUser
            )
        ) {
            $result->setResult(CommandResult::RESULT_CONFLICT);
            $result->setMessage('This WordPress user is already linked to another Amelia user.');
            $result->setData([]);

            return $result;
        }

        if (!empty($fields['externalId']) && SuperAdminRoleService::userHasRole((int)$fields['externalId'])) {
            $result->setResult(CommandResult::RESULT_CONFLICT);
            $result->setMessage('Superadmin users cannot be assigned Amelia roles.');
            $result->setData([]);

            return $result;
        }

        $userRepository->beginTransaction();

        if ($userId = $userRepository->add($user)) {
            $user->setId(new Id($userId));

            $userAS->createWpUserFromRequestIfAllowed(
                isset($fields['externalId']) ? $fields['externalId'] : null,
                $userId,
                $user,
                Entities::CUSTOMER,
                null,
                $currentUser
            );

            $result->setResult(CommandResult::RESULT_SUCCESS);
            $result->setMessage('Successfully added new user.');
            $result->setData(
                [
                    Entities::USER => $user->toArray()
                ]
            );

            $userRepository->commit();

            return $result;
        }

        $userRepository->rollback();

        return $result;
    }

    /**
     * @param Collection   $bookings
     * @param AbstractUser $user
     *
     * @return boolean
     */
    public function hasCustomerBooking($bookings, $user): bool
    {
        $isCustomerBooking = false;

        /** @var CustomerBooking $booking */
        foreach ($bookings->getItems() as $booking) {
            if ($user && $booking->isCustomerOrBooker($user->getId()->getValue())) {
                $isCustomerBooking = true;

                break;
            }
        }

        return $isCustomerBooking;
    }

    /**
     * Create a new user if doesn't exists. For adding appointment from the front-end.
     *
     * @param array         $userData
     * @param CommandResult $result
     * @param bool          $validateUserName
     * @param bool          $updateExisting
     * @param string        $requestType
     *
     * @return AbstractUser
     *
     * @throws InvalidArgumentException
     * @throws QueryExecutionException
     */
    public function getNewOrExistingCustomer(
        $userData,
        $result,
        $validateUserName,
        $updateExisting = true,
        string $requestType = Entities::APPOINTMENT
    ): AbstractUser {
        /** @var AbstractUser $loggedInUser */
        $loggedInUser = $this->container->get('logged.in.user');

        if (
            $loggedInUser &&
            (
                $loggedInUser->getType() === AbstractUser::USER_ROLE_ADMIN ||
                $loggedInUser->getType() === AbstractUser::USER_ROLE_MANAGER
            )
        ) {
            $userData['type'] = AbstractUser::USER_ROLE_CUSTOMER;

            $userData['externalId'] = null;
        } elseif (
            $loggedInUser &&
            $loggedInUser->getType() === AbstractUser::USER_ROLE_CUSTOMER &&
            $loggedInUser->getExternalId()
        ) {
            $userData['type'] = AbstractUser::USER_ROLE_CUSTOMER;

            $userData['externalId'] = $loggedInUser->getExternalId()->getValue();
        } elseif (
            $loggedInUser &&
            $loggedInUser->getType() === AbstractUser::USER_ROLE_CUSTOMER
        ) {
            $userData['type'] = AbstractUser::USER_ROLE_CUSTOMER;

            $userData['externalId'] = null;
        }

        /** @var Customer $user */
        $user = UserFactory::create($userData);

        /** @var UserRepository $userRepository */
        $userRepository = $this->container->get('domain.users.repository');

        // Check if email already exists
        $userWithSameMail = $userRepository->getByEmail($user->getEmail()->getValue());

        // Check if phone already exists
        $userWithSamePhone = $user->getPhone() ? $userRepository->getByPhone($user->getPhone()->getValue()) : null;

        if ($userWithSameMail || $userWithSamePhone) {
            $userWithSameValue = $userWithSameMail ?: $userWithSamePhone;

            /** @var SettingsService $settingsService */
            $settingsService = $this->container->get('domain.settings.service');

            // If email already exists, check if First Name and Last Name from request are same with the First Name
            // and Last Name from $userWithSameMail. If these are not same return error message.
            if (
                $settingsService->getSetting('roles', 'inspectCustomerInfo') &&
                $validateUserName &&
                (strtolower(trim($userWithSameValue->getFirstName()->getValue())) !==
                    strtolower(trim($user->getFirstName()->getValue())) ||
                    strtolower(trim($userWithSameValue->getLastName()->getValue())) !==
                    strtolower(trim($user->getLastName()->getValue())))
            ) {
                $result->setResult(CommandResult::RESULT_ERROR);
                $result->setData($userWithSameMail ? ['emailError' => true] : ['phoneError' => true]);
            } else {
                if ($updateExisting) {
                    /** @var Id|null $matchedCustomerId */
                    $matchedCustomerId = $userWithSameValue->getId();
                    $canUpdateExistingProfile = false;

                    if ($matchedCustomerId && $matchedCustomerId->getValue()) {
                        /** @var BookingApplicationService $bookingAS */
                        $bookingAS = $this->container->get('application.booking.booking.service');
                        $canUpdateExistingProfile = $bookingAS->canUseExistingCustomerData(
                            $matchedCustomerId->getValue(),
                            $requestType
                        );
                    }

                    if ($canUpdateExistingProfile) {
                        /** @var Email|null $customerEmail */
                        $customerEmail = $userWithSameValue->getEmail();
                        /** @var Email|null $requestEmail */
                        $requestEmail = $user->getEmail();

                        $existingEmail = $customerEmail
                            ? trim((string)$customerEmail->getValue())
                            : '';
                        $incomingEmail = $requestEmail
                            ? trim((string)$requestEmail->getValue())
                            : '';

                        if (
                            $existingEmail === '' &&
                            $incomingEmail !== '' &&
                            isset($bookingAS) &&
                            $bookingAS->canBackfillExistingCustomerEmail(
                                $matchedCustomerId ? $matchedCustomerId->getValue() : null,
                                $requestType
                            )
                        ) {
                            $userRepository->updateFieldById(
                                $userWithSameValue->getId()->getValue(),
                                $incomingEmail,
                                'email'
                            );
                            $userWithSameValue->setEmail(new Email($incomingEmail));
                        }

                        if (
                            empty($userWithSameValue->getPhone() ? $userWithSameValue->getPhone()->getValue() : null) &&
                            !empty($user->getPhone() ? $user->getPhone()->getValue() : null)
                        ) {
                            $userRepository->updateFieldById(
                                $userWithSameValue->getId()->getValue(),
                                $user->getPhone()->getValue(),
                                'phone'
                            );
                            $userWithSameValue->setPhone(new Phone($user->getPhone()->getValue()));

                            if (
                                empty($userWithSameValue->getCountryPhoneIso() ? $userWithSameValue->getCountryPhoneIso()->getValue() : null) &&
                                !empty($user->getCountryPhoneIso() ? $user->getCountryPhoneIso()->getValue() : null)
                            ) {
                                $userRepository->updateFieldById(
                                    $userWithSameValue->getId()->getValue(),
                                    $user->getCountryPhoneIso()->getValue(),
                                    'countryPhoneIso'
                                );

                                $userWithSameValue->setCountryPhoneIso(new Name($user->getCountryPhoneIso()->getValue()));
                            }
                        }
                    }
                }
            }

            return $userWithSameValue;
        }

        return $user;
    }

    /**
     * @param array<string, mixed> $attendeeData
     *
     * @throws InvalidArgumentException
     * @throws QueryExecutionException
     */
    public function getNewOrExistingAttendee(
        array $attendeeData,
        ?int $bookerId,
        bool $save,
        string $requestType = Entities::APPOINTMENT
    ): Customer {
        /** @var UserRepository $userRepository */
        $userRepository = $this->container->get('domain.users.repository');

        $firstName = trim((string)($attendeeData['firstName'] ?? ''));
        $lastName  = trim((string)($attendeeData['lastName'] ?? ''));
        $email     = trim((string)($attendeeData['email'] ?? ''));
        $phone     = trim((string)($attendeeData['phone'] ?? ''));

        $countryPhoneIso = !empty($attendeeData['countryPhoneIso']) ? (string)$attendeeData['countryPhoneIso'] : null;

        if ($bookerId) {
            /** @var CustomerRepository $customerRepository */
            $customerRepository = $this->container->get('domain.users.customers.repository');

            /** @var Customer $knownAttendee */
            foreach ($customerRepository->getKnownAttendees($bookerId)->getItems() as $knownAttendee) {
                if (
                    $this->isSameText($knownAttendee->getFirstName()->getValue(), $firstName) &&
                    $this->isSameText($knownAttendee->getLastName()->getValue(), $lastName) &&
                    $this->isSameOrEmpty(
                        strtolower(trim((string)$knownAttendee->getEmail()->getValue())),
                        strtolower($email)
                    ) &&
                    $this->isSameOrEmpty(
                        trim((string)$knownAttendee->getPhone()->getValue()),
                        $phone
                    )
                ) {
                    if ($save) {
                        $this->fillAttendeeContacts(
                            $knownAttendee,
                            $email,
                            $phone,
                            $countryPhoneIso,
                            $bookerId,
                            $requestType
                        );
                    }

                    return $knownAttendee;
                }
            }
        }

        if ($email !== '' && $userRepository->getByEmail($email)) {
            $email = '';
        }

        if ($phone !== '' && $userRepository->getByPhone($phone)) {
            $phone = '';
        }

        /** @var Customer $attendee */
        $attendee = UserFactory::create(
            [
                'type'            => AbstractUser::USER_ROLE_CUSTOMER,
                'firstName'       => $firstName,
                'lastName'        => $lastName,
                'email'           => $email !== '' ? $email : null,
                'phone'           => $phone !== '' ? $phone : null,
                'countryPhoneIso' => $phone !== '' ? $countryPhoneIso : null,
                'translations'    => !empty($attendeeData['translations']) ? $attendeeData['translations'] : null,
                'externalId'      => null,
            ]
        );

        return $attendee;
    }

    private function isSameText(string $stored, string $entered): bool
    {
        return strtolower(trim($stored)) === strtolower(trim($entered));
    }

    private function isSameOrEmpty(string $stored, string $entered): bool
    {
        return $stored === '' || $entered === '' || $stored === $entered;
    }

    /**
     * @throws QueryExecutionException
     * @throws InvalidArgumentException
     */
    private function fillAttendeeContacts(
        Customer $attendee,
        string $email,
        string $phone,
        ?string $countryPhoneIso,
        int $bookerId,
        string $requestType
    ): void {
        /** @var UserRepository $userRepository */
        $userRepository = $this->container->get('domain.users.repository');

        /** @var BookingApplicationService $bookingAS */
        $bookingAS = $this->container->get('application.booking.booking.service');

        if (
            $email !== '' &&
            !$attendee->getEmail()->getValue() &&
            $bookingAS->canBackfillExistingCustomerEmail($bookerId, $requestType) &&
            !$userRepository->getByEmail($email)
        ) {
            $userRepository->updateFieldById($attendee->getId()->getValue(), $email, 'email');

            $attendee->setEmail(new Email($email));
        }

        if (
            $phone !== '' &&
            !$attendee->getPhone()->getValue() &&
            $bookingAS->canUseExistingCustomerData($bookerId, $requestType) &&
            !$userRepository->getByPhone($phone)
        ) {
            $userRepository->updateFieldById($attendee->getId()->getValue(), $phone, 'phone');

            $attendee->setPhone(new Phone($phone));

            /** @var Name|null $storedCountryPhoneIso */
            $storedCountryPhoneIso = $attendee->getCountryPhoneIso();

            if ($countryPhoneIso && (!$storedCountryPhoneIso || !$storedCountryPhoneIso->getValue())) {
                $userRepository->updateFieldById($attendee->getId()->getValue(), $countryPhoneIso, 'countryPhoneIso');

                $attendee->setCountryPhoneIso(new Name($countryPhoneIso));
            }
        }
    }

    /**
     * @throws QueryExecutionException
     * @throws InvalidArgumentException
     */
    public function getPayer(AbstractCustomerBooking $booking): ?Customer
    {
        /** @var Id|null $payerId */
        $payerId = $booking->getPayerId();

        if (!$payerId) {
            return null;
        }

        /** @var UserRepository $userRepository */
        $userRepository = $this->container->get('domain.users.repository');

        try {
            $payer = $userRepository->getById($payerId->getValue());
        } catch (NotFoundException $e) {
            return null;
        }

        return $payer instanceof Customer ? $payer : null;
    }

    /**
     * @param AbstractUser $user
     * @param Collection   $reservations
     *
     * @return void
     *
     * @throws InvalidArgumentException
     */
    public function removeBookingsForOtherCustomers($user, $reservations): void
    {
        $isCustomer = $user === null || ($user && $user->getType() === AbstractUser::USER_ROLE_CUSTOMER);

        /** @var AbstractBooking $reservation */
        foreach ($reservations->getItems() as $reservation) {
            /** @var CustomerBooking $booking */
            foreach ($reservation->getBookings()->getItems() as $key => $booking) {
                if (
                    $isCustomer &&
                    (!$user || !$booking->isCustomerOrBooker($user->getId()->getValue()))
                ) {
                    $reservation->getBookings()->deleteItem($key);
                }
            }
        }
    }

    /**
     * @param Customer $customer
     * @param bool     $isNewCustomer
     * @param bool     $sendNewUserNotification
     * @param bool     $isImport
     *
     * @return void
     */
    public function setWPUserForCustomer($customer, $isNewCustomer, $sendNewUserNotification = true, $isImport = false)
    {
        /** @var SettingsService $settingsService */
        $settingsService = $this->container->get('domain.settings.service');

        $createNewUser = $settingsService->getSetting('roles', 'automaticallyCreateCustomer');

        if ($createNewUser && $isNewCustomer && $customer && $customer->getEmail()) {
            /** @var UserApplicationService $userAS */
            $userAS = $this->container->get('application.user.service');

            try {
                if ($customer->getExternalId()) {
                    $userAS->setWpUserIdForExistingUser($customer->getId()->getValue(), $customer, Entities::CUSTOMER);
                } else {
                    $wpUserCreated = $isImport
                        ? $userAS->setWpUserIdForNewUserImported(
                            $customer->getId()->getValue(),
                            $customer,
                            Entities::CUSTOMER
                        )
                        : $userAS->setWpUserIdForNewUser(
                            $customer->getId()->getValue(),
                            $customer,
                            Entities::CUSTOMER,
                            null,
                            $sendNewUserNotification
                        );

                    if ($wpUserCreated) {
                        do_action('AmeliaCustomerWPCreated', $customer->toArray(), $this->container);
                        do_action('amelia_customer_wp_created', $customer->toArray(), $this->container);
                    }
                }
            } catch (Exception $e) {
            }
        }

        if ($createNewUser && $customer && $customer->getExternalId()) {
            $customer->setExternalId(new Id($customer->getExternalId()->getValue()));
        }
    }

    /**
     * @param AbstractUser|Customer $customer
     *
     * @return boolean
     *
     * @throws ContainerValueNotFoundException
     * @throws QueryExecutionException
     * @throws InvalidArgumentException
     */
    public function delete($customer): bool
    {
        /** @var AppointmentRepository $appointmentRepository */
        $appointmentRepository = $this->container->get('domain.booking.appointment.repository');

        /** @var CustomerBookingEventPeriodRepository $bookingEventPeriodRepository */
        $bookingEventPeriodRepository = $this->container->get('domain.booking.customerBookingEventPeriod.repository');

        /** @var CustomerBookingRepository $bookingRepository */
        $bookingRepository = $this->container->get('domain.booking.customerBooking.repository');

        /** @var PaymentRepository $paymentRepository */
        $paymentRepository = $this->container->get('domain.payment.repository');

        /** @var BookingApplicationService $bookingApplicationService */
        $bookingApplicationService = $this->container->get('application.booking.booking.service');

        /** @var UserRepository $userRepository */
        $userRepository = $this->container->get('domain.users.repository');

        /** @var PackageCustomerRepository $packageCustomerRepository */
        $packageCustomerRepository = $this->container->get('domain.bookable.packageCustomer.repository');

        /** @var PackageCustomerServiceRepository $packageCustomerServiceRepository */
        $packageCustomerServiceRepository = $this->container->get('domain.bookable.packageCustomerService.repository');

        /** @var PaymentApplicationService $paymentAS */
        $paymentAS = $this->container->get('application.payment.service');

        /** @var EventApplicationService $eventAS */
        $eventAS = $this->container->get('application.booking.event.service');

        /** @var AbstractMailchimpService $mailchimpService */
        $mailchimpService = $this->container->get('infrastructure.mailchimp.service');

        /** @var SettingsService $settingsService */
        $settingsService = $this->container->get('domain.settings.service');

        $appointments = $appointmentRepository->getFiltered(
            [
                'customerId' => $customer->getId()->getValue()
            ]
        );

        /** @var Appointment $appointment */
        foreach ($appointments->getItems() as $appointment) {
            /** @var CustomerBooking $booking */
            foreach ($appointment->getBookings()->getItems() as $booking) {
                if ($booking->getCustomer()->getId()->getValue() !== $customer->getId()->getValue()) {
                    continue;
                }

                // Reviews have no foreign key, and this path used to delete the booking row directly.
                // BookingApplicationService::delete() removes the review with the payments and extras.
                if (!$bookingApplicationService->delete($booking)) {
                    return false;
                }
            }
        }

        /** @var Collection $packageCustomerCollection */
        $packageCustomerCollection = $packageCustomerRepository->getByEntityId(
            $customer->getId()->getValue(),
            'customerId'
        );

        /** @var PackageCustomer $packageCustomer */
        foreach ($packageCustomerCollection->getItems() as $packageCustomer) {
            /** @var Collection $payments */
            $payments = $paymentRepository->getByEntityId(
                $packageCustomer->getId()->getValue(),
                'packageCustomerId'
            );

            /** @var Payment $payment */
            foreach ($payments->getItems() as $payment) {
                if (!$paymentAS->delete($payment)) {
                    return false;
                }
            }

            if (
                !$packageCustomerServiceRepository->deleteByEntityId(
                    $packageCustomer->getId()->getValue(),
                    'packageCustomerId'
                ) || !$packageCustomerRepository->delete($packageCustomer->getId()->getValue())
            ) {
                return false;
            }
        }

        /** @var Collection $events */
        $events = $eventAS->getEventsByCriteria(
            [
                'customerId' => $customer->getId()->getValue(),
            ],
            [
                'fetchBookings' => true,
            ],
            0
        );

        /** @var Event $event */
        foreach ($events->getItems() as $event) {
            /** @var CustomerBooking $booking */
            foreach ($event->getBookings()->getItems() as $bookingId => $booking) {
                if ($booking->getCustomerId()->getValue() !== $customer->getId()->getValue()) {
                    continue;
                }

                /** @var Collection $payments */
                $payments = $paymentRepository->getByEntityId($booking->getId()->getValue(), 'customerBookingId');

                /** @var Payment $payment */
                foreach ($payments->getItems() as $payment) {
                    if (!$paymentAS->delete($payment)) {
                        return false;
                    }
                }

                if (
                    !$bookingEventPeriodRepository->deleteByEntityId($bookingId, 'customerBookingId') ||
                    !$bookingRepository->delete($bookingId)
                ) {
                    return false;
                }
            }
        }

        $bookingRepository->updateFieldByColumn('bookedById', null, 'bookedById', $customer->getId()->getValue());

        $packageCustomerRepository->updateFieldByColumn('bookedById', null, 'bookedById', $customer->getId()->getValue());

        if (
            $settingsService->isFeatureEnabled('mailchimp') &&
            $customer->getEmail() && $customer->getEmail()->getValue()
        ) {
            $mailchimpService->deleteSubscriber($customer->getEmail()->getValue());
        }

        return $userRepository->delete($customer->getId()->getValue());
    }
}
