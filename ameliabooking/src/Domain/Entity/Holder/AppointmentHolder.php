<?php

/**
 * @copyright © Melograno Ventures. All rights reserved.
 * @licence   See LICENCE.md for license details.
 */

namespace AmeliaBooking\Domain\Entity\Holder;

use AmeliaBooking\Domain\Entity\Booking\Appointment\Appointment;
use AmeliaBooking\Domain\Entity\Booking\Appointment\CustomerBooking;

/**
 * Class AppointmentHolder
 *
 * @package AmeliaBooking\Domain\Entity\Holder
 */
class AppointmentHolder
{
    /** @var Appointment */
    private $appointment;

    /** @var CustomerBooking */
    private $booking;

    /** @var int */
    private $bookingKey;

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
     * @return CustomerBooking
     */
    public function getBooking()
    {
        return $this->booking;
    }

    /**
     * @param CustomerBooking $booking
     */
    public function setBooking(CustomerBooking $booking)
    {
        $this->booking = $booking;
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
}
