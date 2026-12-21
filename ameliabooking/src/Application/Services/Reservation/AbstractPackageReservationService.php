<?php

namespace AmeliaBooking\Application\Services\Reservation;

use AmeliaBooking\Application\Commands\CommandResult;
use AmeliaBooking\Application\Services\Bookable\BookableApplicationService;
use AmeliaBooking\Application\Services\Helper\HelperService;
use AmeliaBooking\Application\Services\Tax\TaxApplicationService;
use AmeliaBooking\Domain\Collection\Collection;
use AmeliaBooking\Domain\Common\Exceptions\InvalidArgumentException;
use AmeliaBooking\Domain\Entity\Bookable\Service\Package;
use AmeliaBooking\Domain\Entity\Bookable\Service\PackageCustomerService;
use AmeliaBooking\Domain\Entity\Bookable\Service\Service;
use AmeliaBooking\Domain\Entity\Booking\Appointment\Appointment;
use AmeliaBooking\Domain\Entity\Booking\Appointment\CustomerBooking;
use AmeliaBooking\Domain\Entity\Entities;
use AmeliaBooking\Domain\Entity\Location\Location;
use AmeliaBooking\Domain\Entity\Payment\Payment;
use AmeliaBooking\Domain\Entity\Tax\Tax;
use AmeliaBooking\Domain\Entity\User\AbstractUser;
use AmeliaBooking\Domain\ValueObjects\Number\Integer\Id;
use AmeliaBooking\Infrastructure\Repository\Bookable\Service\PackageCustomerRepository;
use AmeliaBooking\Infrastructure\Repository\Bookable\Service\PackageCustomerServiceRepository;
use AmeliaBooking\Infrastructure\Repository\Bookable\Service\PackageRepository;
use AmeliaBooking\Infrastructure\Repository\Booking\Appointment\AppointmentRepository;
use AmeliaBooking\Infrastructure\Repository\Location\LocationRepository;
use AmeliaBooking\Infrastructure\Repository\User\CustomerRepository;
use Exception;

/**
 * Class AbstractPackageReservationService
 *
 * Shared package reservation read path for invoice generation across licence tiers.
 * Invoice generation still has to describe a payment that was taken earlier.
 *
 * @package AmeliaBooking\Application\Services\Reservation
 */
abstract class AbstractPackageReservationService extends AppointmentReservationService
{
    /**
     * @return string
     */
    public function getType(): string
    {
        return Entities::PACKAGE;
    }

    /**
     * @param CustomerBooking|null $booking
     * @param Package              $bookable
     * @param bool                 $invoice
     *
     * @return array
     * @throws InvalidArgumentException
     */
    public function getPaymentAmount($booking, $bookable, $invoice = false): array
    {
        /** @var TaxApplicationService $taxApplicationService */
        $taxApplicationService = $this->container->get('application.tax.service');

        /** @var Tax $packageTax */
        $packageTax = $booking ? $this->getTax($booking->getTax()) : null;

        $price = $bookable->getPrice()->getValue();

        if (!$bookable->getCalculatedPrice()->getValue() && $bookable->getDiscount()->getValue()) {
            $subtraction = $price / 100 * ((float)$bookable->getDiscount()->getValue() ?: 0);

            $price = $bookable->getPrice()->getValue() - $subtraction;
        }

        $bookingPrice = $price;

        $hasIncludedTax = $packageTax && !$packageTax->getExcluded()->getValue();
        $coupon = $this->getPersistedCoupon($booking ? $booking->getCoupon() : null);
        $hasCoupon = $coupon !== null;

        if ($hasIncludedTax) {
            // Always calculate base price for invoiceSubtotal
            $invoiceSubtotal = $taxApplicationService->getBasePrice($price, $packageTax);

            // Only adjust $price if a coupon is applied
            if ($hasCoupon) {
                $price = $invoiceSubtotal;
            }
        } else {
            $invoiceSubtotal = $price;
        }

        $priceForTax = $invoiceSubtotal;

        $subtraction = 0;

        $reductionAmount = [
            'deduction' => 0,
            'discount'  => 0,
        ];

        if ($coupon) {
            $reductionAmount['discount'] = $price / 100 * ($coupon->getDiscount()->getValue() ?: 0);

            $reductionAmount['deduction'] = $coupon->getDeduction()->getValue();

            $subtraction = $reductionAmount['discount'] + $reductionAmount['deduction'];

            $price = max($price - $subtraction, 0);

            $priceForTax = $price;
        }

        $invoiceTax = 0;
        if ($packageTax) {
            $invoiceTax = $this->getTaxAmount($packageTax, $priceForTax);
        }

        if ($packageTax && ($packageTax->getExcluded()->getValue() || $subtraction)) {
            $price += $this->getTaxAmount($packageTax, $price);
        }

        $price = (float)max(round($price, 2), 0);

        $couponReduction = $reductionAmount['discount'] + $reductionAmount['deduction'];

        return [
            'price' => apply_filters('amelia_modify_payment_amount', $price, $booking),
            'discount' => $reductionAmount['discount'],
            'deduction' => $reductionAmount['deduction'],
            'unit_price' => $bookingPrice,
            'qty'        => 1,
            'tax'        => $packageTax ? $this->getTaxAmount($packageTax, $invoiceSubtotal) : 0,
            'bookable'   => round($invoiceSubtotal, 4),
            'subtotal'   => round($invoiceSubtotal, 4),
            'total_tax'  => $invoiceTax,
            'tax_rate'   => $packageTax ? $this->getTaxRate($packageTax) : '',
            'tax_type'   => $packageTax ? $packageTax->getType()->getValue() : '',
            'tax_excluded' => $packageTax ? $packageTax->getExcluded()->getValue() : false,
            'full_discount' => $reductionAmount['discount'] + $reductionAmount['deduction'],
            'listed_bookable' => round($bookingPrice, 4),
            'listed_subtotal' => round($bookingPrice, 4),
            'listed_discount' => $hasIncludedTax && $couponReduction > 0
                ? round($bookingPrice - $price, 4)
                : $couponReduction,
            'listed_tax'      => $hasIncludedTax ? 0 : $invoiceTax,
        ];
    }

    /**
     * @param Payment $payment
     * boolean $fromLink
     *
     * @return CommandResult
     * @throws InvalidArgumentException
     * @throws Exception
     */
    public function getReservationByPayment($payment, $fromLink = false): CommandResult
    {
        $result = new CommandResult();

        /** @var AppointmentRepository $appointmentRepository */
        $appointmentRepository = $this->container->get('domain.booking.appointment.repository');

        /** @var CustomerRepository $customerRepository */
        $customerRepository = $this->container->get('domain.users.customers.repository');

        /** @var LocationRepository $locationRepository */
        $locationRepository = $this->container->get('domain.locations.repository');

        /** @var PackageRepository $packageRepository */
        $packageRepository = $this->container->get('domain.bookable.package.repository');

        /** @var PackageCustomerServiceRepository $packageCustomerServiceRepository */
        $packageCustomerServiceRepository = $this->container->get('domain.bookable.packageCustomerService.repository');

        /** @var BookableApplicationService $bookableAS */
        $bookableAS = $this->container->get('application.bookable.service');

        /** @var Collection $packageCustomerServices */
        $packageCustomerServices = $packageCustomerServiceRepository->getByCriteria(
            ['packagesCustomers' => [$payment->getPackageCustomerId()->getValue()]]
        );

        $packageId = null;

        $customerId = null;

        $packageCustomerId = null;

        $packageCustomer = null;

        /** @var PackageCustomerService $packageCustomerService */
        foreach ($packageCustomerServices->getItems() as $packageCustomerService) {
            $packageId = $packageCustomerService->getPackageCustomer()->getPackageId()->getValue();

            $customerId = $packageCustomerService->getPackageCustomer()->getCustomerId()->getValue();

            $packageCustomerId = $packageCustomerService->getPackageCustomer()->getId()->getValue();

            $packageCustomer = $packageCustomerService->getPackageCustomer();

            break;
        }

        /** @var Package $package */
        $package = $packageId ? $packageRepository->getById($packageId) : null;

        $packageData = [];

        /** @var Collection $appointments */
        $appointments = $appointmentRepository->getFiltered(
            ['packageCustomerServices' => $packageCustomerServices->keys()]
        );

        $firstBooking = null;

        $firstAppointment = null;

        $firstService = null;

        /** @var Appointment $packageAppointment */
        foreach ($appointments->getItems() as $packageAppointment) {
            if ($packageAppointment->getLocationId()) {
                /** @var Location $location */
                $location = $locationRepository->getById($packageAppointment->getLocationId()->getValue());

                $packageAppointment->setLocation($location);
            }

            /** @var CustomerBooking $packageBooking */
            foreach ($packageAppointment->getBookings()->getItems() as $packageBooking) {
                if (
                    $packageBooking->getPackageCustomerService() &&
                    in_array(
                        $packageBooking->getPackageCustomerService()->getId()->getValue(),
                        $packageCustomerServices->keys()
                    )
                ) {
                    /** @var Service $packageService */
                    $packageService = $bookableAS->getAppointmentService(
                        $packageAppointment->getServiceId()->getValue(),
                        $packageAppointment->getProviderId()->getValue()
                    );

                    if ($firstBooking === null) {
                        $firstBooking = $packageBooking;

                        $this->setToken($firstBooking);

                        $firstAppointment = $packageAppointment;

                        $firstService = $packageService;

                        continue;
                    }

                    // Each package booking carries its own token so the client can authorize it (e.g. ICS export).
                    $this->setToken($packageBooking);

                    $packageData[] = [
                        'type'                     => Entities::APPOINTMENT,
                        Entities::APPOINTMENT      => $packageAppointment->toArray(),
                        Entities::BOOKING          => $packageBooking->toArray(),
                        'appointmentStatusChanged' => true,
                        'utcTime'                  => $this->getBookingPeriods(
                            $packageAppointment,
                            $packageBooking,
                            $packageService
                        ),
                        'isRetry'                  => !$fromLink,
                        'fromLink'                 => $fromLink
                    ];
                }
            }
        }

        /** @var AbstractUser $customer */
        $customer = $customerRepository->getById($customerId);

        $customerCabinetUrl = '';

        if ($customer->getEmail() && $customer->getEmail()->getValue()) {
            /** @var HelperService $helperService */
            $helperService = $this->container->get('application.helper.service');

            $locale = '';

            if ($firstBooking && $firstBooking->getInfo() && $firstBooking->getInfo()->getValue()) {
                $info = json_decode($firstBooking->getInfo()->getValue(), true);

                $locale = !empty($info['locale']) ? $info['locale'] : '';
            }

            /** @var Id|null $customerEntityId */
            $customerEntityId = $customer->getId();

            $customerCabinetUrl = $helperService->getCustomerCabinetUrl(
                $customer->getEmail()->getValue(),
                null,
                null,
                null,
                $locale,
                false,
                $customerEntityId ? $customerEntityId->getValue() : null
            );
        }

        /** @var PackageCustomerRepository $packageCustomerRepository */
        $packageCustomerRepository = $this->container->get('domain.bookable.packageCustomer.repository');

        $packageCustomerToken = null;

        if ($packageCustomerId) {
            $packageToken = $packageCustomerRepository->getToken($packageCustomerId);

            $packageCustomerToken = !empty($packageToken['token']) ? $packageToken['token'] : null;
        }

        $result->setData(
            [
                'type'                     => Entities::APPOINTMENT,
                Entities::APPOINTMENT      => $firstAppointment ? $firstAppointment->toArray() : null,
                Entities::BOOKING          => $firstBooking ? $firstBooking->toArray() : null,
                'customer'                 => $customer->toArray(),
                'packageId'                => $packageId,
                'recurring'                => $packageData,
                'appointmentStatusChanged' => false,
                'utcTime'                  => $firstAppointment && $firstBooking ? $this->getBookingPeriods(
                    $firstAppointment,
                    $firstBooking,
                    $firstService
                ) : [],
                'bookable'                 => $package ? $package->toArray() : null,
                'isRetry'                  => !$fromLink,
                'fromLink'                 => $fromLink,
                'paymentId'                => $payment->getId()->getValue(),
                'packageCustomer'          => $packageCustomer->toArray(),
                'packageCustomerId'        => $packageCustomerId,
                'packageCustomerToken'     => $packageCustomerToken,
                'payment'                  => [
                    'id'           => $payment->getId()->getValue(),
                    'amount'       => $payment->getAmount()->getValue(),
                    'gateway'      => $payment->getGateway()->getName()->getValue(),
                    'gatewayTitle' => $payment->getGatewayTitle() ? $payment->getGatewayTitle()->getValue() : '',
                    'invoiceNumber' => $payment->getInvoiceNumber() ? $payment->getInvoiceNumber()->getValue() : '',
                ],
                'customerCabinetUrl'       => $customerCabinetUrl,
            ]
        );

        return $result;
    }
}
