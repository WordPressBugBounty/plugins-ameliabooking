<?php

/**
 * @copyright © Melograno Ventures. All rights reserved.
 * @licence   See LICENCE.md for license details.
 */

namespace AmeliaBooking\Domain\Repository\Booking\Appointment;

use AmeliaBooking\Domain\Repository\BaseRepositoryInterface;

/**
 * Interface CustomerBookingExtraRepositoryInterface
 *
 * @package AmeliaBooking\Domain\Repository\Booking\Appointment
 */
interface CustomerBookingExtraRepositoryInterface extends BaseRepositoryInterface
{
    /**
     * @param int    $entityId
     * @param string $entityColumnName
     *
     * @return bool
     */
    public function deleteByEntityId($entityId, $entityColumnName): bool;
}
