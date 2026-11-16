<?php

/**
 * @copyright © Melograno Ventures. All rights reserved.
 * @licence   See LICENCE.md for license details.
 */

namespace AmeliaBooking\Domain\Entity\Holder;

use AmeliaBooking\Domain\Collection\Collection;
use AmeliaBooking\Domain\Entity\User\Customer;

/**
 * Class CartAppointmentsHolder
 *
 * @package AmeliaBooking\Domain\Entity\Holder
 */
class CartAppointmentsHolder
{
    /** @var Customer */
    private $customer;

    /** @var array */
    private $icsFiles;

    /** @var array */
    private $invoices;

    /** @var Collection */
    private $appointments;

    /**
     * @return Customer
     */
    public function getCustomer()
    {
        return $this->customer;
    }

    /**
     * @param Customer $customer
     */
    public function setCustomer(Customer $customer)
    {
        $this->customer = $customer;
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
    public function getAppointments()
    {
        return $this->appointments;
    }

    /**
     * @param Collection $appointments
     */
    public function setAppointments(Collection $appointments)
    {
        $this->appointments = $appointments;
    }
}
