<?php

/**
 * @copyright © Melograno Ventures. All rights reserved.
 * @licence   See LICENCE.md for license details.
 */

namespace AmeliaBooking\Application\Services\Placeholder;

use AmeliaBooking\Application\Services\Helper\HelperService;
use AmeliaBooking\Domain\Collection\Collection;
use AmeliaBooking\Domain\Common\Exceptions\InvalidArgumentException;
use AmeliaBooking\Domain\Entity\Entities;
use AmeliaBooking\Domain\Entity\User\AbstractUser;
use AmeliaBooking\Domain\Entity\User\Customer;
use AmeliaBooking\Domain\Factory\User\UserFactory;
use AmeliaBooking\Domain\Services\Settings\SettingsService;
use AmeliaBooking\Domain\ValueObjects\Number\Integer\Id;
use AmeliaBooking\Infrastructure\Common\Exceptions\NotFoundException;
use AmeliaBooking\Infrastructure\Common\Exceptions\QueryExecutionException;
use AmeliaBooking\Infrastructure\WP\Translations\BackendStrings;

/**
 * Class AppointmentsPlaceholderService
 *
 * @package AmeliaBooking\Application\Services\Placeholder
 */
class AppointmentsPlaceholderService extends AppointmentPlaceholderService
{
    /**
     * @param string $type
     *
     * @return array
     */
    public function getEntityPlaceholdersDummyData($type): array
    {
        /** @var SettingsService $settingsService */
        $settingsService = $this->container->get('domain.settings.service');

        /** @var HelperService $helperService */
        $helperService = $this->container->get('application.helper.service');

        $dateFormat = $settingsService->getSetting('wordpress', 'dateFormat');
        $timeFormat = $settingsService->getSetting('wordpress', 'timeFormat');

        $timestamp = date_create()->getTimestamp();

        $this->getPlaceholdersData(
            [
                'recurring' => [],
            ],
            null,
            $type,
            [
                'firstName' => 'John Doe',
                'lastName'  => 'John Doe',
                'email'     => 'johndoe@example.com',
                'phone'     => '(555) 555-1234',
            ],
            false
        );


        return [
            'appointment_id'          => '1',
            'appointment_date'        => date_i18n($dateFormat, $timestamp),
            'appointment_date_time'   => date_i18n($dateFormat . ' ' . $timeFormat, $timestamp),
            'appointment_start_time'  => date_i18n($timeFormat, $timestamp),
            'appointment_end_time'    => date_i18n($timeFormat, date_create('1 hour')->getTimestamp()),
            'appointment_notes'       => 'Appointment note',
            'appointment_price'       => $helperService->getFormattedPrice(100),
            'payment_due_amount'      => $helperService->getFormattedPrice(80),
            'appointment_cancel_url'  => 'http://cancel_url.com',
            'zoom_join_url'           => $type === 'email' ?
                '<a href="#">' . BackendStrings::get('zoom_click_to_join') . '</a>' : 'https://join_zoom_link.com',
            'zoom_host_url'           => $type === 'email' ?
                '<a href="#">' . BackendStrings::get('zoom_click_to_start') . '</a>' : 'https://start_zoom_link.com',
            'google_meet_url'         => 'https://join_google_meet_link.com',
            'lesson_space_url'        => 'https://lessonspace.com/room-id',
            'microsoft_teams_url'     => 'https://join_microsoft_teams_link.com',
            'appointment_duration'    => $helperService->secondsToNiceDuration(1800),
            'appointment_deposit_payment'     => $helperService->getFormattedPrice(20),
            'appointment_status'      => BackendStrings::get('approved'),
            'category_name'           => 'Category Name',
            'service_description'     => 'Service Description',
            'reservation_description' => 'Service Description',
            'service_duration'        => $helperService->secondsToNiceDuration(5400),
            'service_name'            => 'Service Name',
            'reservation_name'        => 'Service Name',
            'service_price'           => $helperService->getFormattedPrice(100),
            'service_extras'          => 'Extra1, Extra2, Extra3'
        ];
    }

    /** @noinspection MoreThanThreeArgumentsInspection */
    /**
     * @param array        $data
     * @param int          $bookingKey
     * @param string       $type
     * @param AbstractUser $customer
     * @param array        $allBookings
     * @param bool         $invoice
     * @param string       $notificationType
     *
     * @return array
     *
     * @throws NotFoundException
     * @throws QueryExecutionException
     * @throws InvalidArgumentException
     */
    public function getPlaceholdersData(
        $data,
        $bookingKey = null,
        $type = null,
        $customer = null,
        $allBookings = null,
        $invoice = false,
        $notificationType = null,
        $notificationContent = null
    ): array {
        $providersData = [];

        foreach ($data['recurring'] as $item) {
            $providersData[$item['appointment']['providerId']][] = $item;
        }

        foreach ($providersData as $providerId => $providerAppointmentsData) {
            $providersData[$providerId] = $this->getRecurringAppointmentsData(
                array_merge($data, ['recurring' => $providerAppointmentsData]),
                $bookingKey,
                $type,
                'cart',
                0
            );
        }

        /** @var Collection $customers */
        $customers = new Collection();

        if (!empty($data['customer'])) {
            $customers->addItem(UserFactory::create($data['customer']));
        } elseif (!empty($data['customers'])) {
            foreach ($data['customers'] as $customerData) {
                $customers->addItem(UserFactory::create($customerData));
            }
        } elseif ($customer && $customer instanceof AbstractUser) {
            $customers->addItem($customer);
        } elseif ($customer && is_array($customer)) {
            $customers->addItem(UserFactory::create($customer));
        }

        $customersPlaceholders = $this->getCustomersPlaceholders($customers, $type, !empty($data['isForCustomer']));

        $bookerFullName = $this->getBookerFullName(
            [
                'bookedById' => $this->getEntityBookedById(array_merge($data, ['type' => Entities::APPOINTMENTS]), null),
                'customer'   => !empty($data['customer']) ? $data['customer'] : null,
            ]
        );

        return array_merge(
            $this->getCompanyData($bookingKey !== null ? $data['bookings'][$bookingKey]['info'] : null),
            $customersPlaceholders,
            [
                'attendee_full_name' => $customersPlaceholders['customer_full_name'],
                'booker_full_name'   => $bookerFullName !== null ? $bookerFullName : $customersPlaceholders['customer_full_name'],
            ],
            $this->getRecurringAppointmentsData($data, $bookingKey, $type, 'cart'),
            [
                'icsFiles'              => !empty($data['icsFiles']) ? $data['icsFiles'] : [],
                'providersAppointments' => $providersData,
                'payment_receipt_url'   => $this->getPaymentReceiptLine($this->getCartPayments($data), $type),
            ]
        );
    }

    /**
     * Payments of every cart item, oldest first, so the receipt line can pick the latest one with a link.
     *
     * One gateway charge covers the whole cart, but its receipt link is stored only on the payments
     * the charge was recorded on, so all items are searched.
     *
     * @param array $data
     *
     * @return array
     */
    private function getCartPayments(array $data): array
    {
        $payments = [];

        foreach ($data['recurring'] as $item) {
            $bookingId = isset($item['booking']['id']) ? $item['booking']['id'] : null;

            if (!empty($item['booking']['payments'])) {
                $payments = array_merge($payments, $item['booking']['payments']);

                continue;
            }

            foreach (!empty($item['appointment']['bookings']) ? $item['appointment']['bookings'] : [] as $booking) {
                if ($bookingId !== null && isset($booking['id']) && $booking['id'] === $bookingId && !empty($booking['payments'])) {
                    $payments = array_merge($payments, $booking['payments']);
                }
            }
        }

        usort(
            $payments,
            function ($a, $b) {
                return (int)(isset($a['id']) ? $a['id'] : 0) <=> (int)(isset($b['id']) ? $b['id'] : 0);
            }
        );

        return $payments;
    }

    /**
     * @param array $entity
     *
     * @param string $subject
     * @param string $body
     * @param int    $userId
     * @return array
     *
     * @throws NotFoundException
     * @throws QueryExecutionException
     */
    public function reParseContentForProvider($entity, $subject, $body, $userId)
    {
        $employeeSubject = $subject;

        $employeeBody = $body;

        foreach ($entity['recurring'] as $recurringData) {
            if ($recurringData['appointment']['providerId'] === $userId) {
                $employeeData = $this->getEmployeeData($recurringData['appointment']);

                $employeeSubject = $this->applyPlaceholders(
                    $subject,
                    $employeeData
                );

                $employeeBody = $this->applyPlaceholders(
                    $body,
                    $employeeData
                );
            }
        }

        return [
            'body'    => $employeeBody,
            'subject' => $employeeSubject,
        ];
    }

    /**
     * @param Collection $customers
     * @param string     $type
     * @param bool       $isForCustomer
     *
     * @return array
     */
    private function getCustomersPlaceholders($customers, $type, $isForCustomer = true): array
    {
        /** @var HelperService $helperService */
        $helperService = $this->container->get('application.helper.service');

        $customerData = [];

        /** @var Customer $customer */
        foreach ($customers->getItems() as $customer) {
            $email = $customer->getEmail() ? $customer->getEmail()->getValue() : '';
            /** @var Id|null $customerId */
            $customerId = $customer->getId();

            $customerData[] = [
                'customer_email'         => $email,
                'customer_first_name'    => $customer->getFirstName() ? $customer->getFirstName()->getValue() : '',
                'customer_last_name'     => $customer->getLastName() ? $customer->getLastName()->getValue() : '',
                'customer_full_name'     => trim(
                    ($customer->getFirstName() ? $customer->getFirstName()->getValue() : '') . ' ' .
                    ($customer->getLastName() ? $customer->getLastName()->getValue() : '')
                ),
                'customer_phone'         => $customer->getPhone() ? $customer->getPhone()->getValue() : '',
                'customer_phone_country' => $customer->getCountryPhoneIso() ? $customer->getCountryPhoneIso()->getValue() : null,
                'customer_phone_local'   => !empty($customer->getPhone() ? $customer->getPhone()->getValue() : '')
                    ? str_replace('+', '', $customer->getPhone() ? $customer->getPhone()->getValue() : '')
                    : '',
                'customer_note'          => $customer->getNote() ? $customer->getNote()->getValue() : '',
                'customer_panel_url'     => $isForCustomer && $email ? $helperService->getCustomerCabinetUrl(
                    $email,
                    $type,
                    null,
                    null,
                    '',
                    false,
                    $customerId ? $customerId->getValue() : null
                ) : '',
            ];
        }

        $join = function ($column) use ($customerData) {
            return implode(
                ', ',
                array_filter(
                    array_column($customerData, $column),
                    function ($value) {
                        return $value !== null && $value !== '';
                    }
                )
            );
        };

        return [
            'customer_email'         => $join('customer_email'),
            'customer_first_name'    => $join('customer_first_name'),
            'customer_last_name'     => $join('customer_last_name'),
            'customer_full_name'     => $join('customer_full_name'),
            'customer_phone'         => $join('customer_phone'),
            'customer_phone_country' => $join('customer_phone_country'),
            'customer_phone_local'   => $join('customer_phone_local'),
            'customer_note'          => $join('customer_note'),
            'customer_panel_url'     => $join('customer_panel_url'),
        ];
    }
}
