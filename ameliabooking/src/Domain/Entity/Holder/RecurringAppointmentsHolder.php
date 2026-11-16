<?php

/**
 * @copyright © Melograno Ventures. All rights reserved.
 * @licence   See LICENCE.md for license details.
 */

namespace AmeliaBooking\Domain\Entity\Holder;

use AmeliaBooking\Domain\Collection\Collection;
use AmeliaBooking\Domain\Entity\Booking\Appointment\Appointment;
use AmeliaBooking\Domain\Entity\Booking\Appointment\CustomerBooking;

/**
 * Class RecurringAppointmentsHolder
 *
 * @package AmeliaBooking\Domain\Entity\Holder
 */
class RecurringAppointmentsHolder
{
    /** @var CustomerBooking */
    private $customerBooking;

    /** @var int */
    private $bookingKey;

    /** @var Appointment */
    private $appointment;

    /** @var Collection */
    private $recurringAppointments;

    /** @var array */
    private $icsFiles;

    /** @var array */
    private $invoices;

    /**
     * @return CustomerBooking
     */
    public function getCustomerBooking()
    {
        return $this->customerBooking;
    }

    /**
     * @param CustomerBooking $customerBooking
     */
    public function setCustomerBooking(CustomerBooking $customerBooking)
    {
        $this->customerBooking = $customerBooking;
    }

    /**
     * @return int
     */
    public function getBookingKey()
    {
        return $this->bookingKey;
    }

    /**
     * @param int $bookingKey
     */
    public function setBookingKey(int $bookingKey)
    {
        $this->bookingKey = $bookingKey;
    }

    /**
     * @return Appointment
     */
    public function getAppointment()
    {
        return $this->appointment;
    }

    /**
     * @param Appointment $appointment
     */
    public function setAppointment(Appointment $appointment)
    {
        $this->appointment = $appointment;
    }

    /**
     * @return array
     */
    public function getIcsFiles()
    {
        return $this->icsFiles;
    }

    /**
     * @param array $icsFiles
     */
    public function setIcsFiles(array $icsFiles)
    {
        $this->icsFiles = $icsFiles;
    }

    /**
     * @return array
     */
    public function getInvoices()
    {
        return $this->invoices;
    }

    /**
     * @param array $invoices
     */
    public function setInvoices(array $invoices)
    {
        $this->invoices = $invoices;
    }

    /**
     * @return Collection
     */
    public function getRecurringAppointments()
    {
        return $this->recurringAppointments;
    }

    /**
     * @param Collection $recurringAppointments
     */
    public function setRecurringAppointments(Collection $recurringAppointments)
    {
        $this->recurringAppointments = $recurringAppointments;
    }
}
