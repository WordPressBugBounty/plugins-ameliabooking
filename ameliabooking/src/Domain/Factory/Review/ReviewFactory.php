<?php

/**
 * @copyright © Melograno Ventures. All rights reserved.
 * @licence   See LICENCE.md for license details.
 */

namespace AmeliaBooking\Domain\Factory\Review;

use AmeliaBooking\Domain\Common\Exceptions\InvalidArgumentException;
use AmeliaBooking\Domain\Entity\Review\Review;
use AmeliaBooking\Domain\Services\DateTime\DateTimeService;
use AmeliaBooking\Domain\ValueObjects\DateTime\DateTimeValue;
use AmeliaBooking\Domain\ValueObjects\Number\Integer\Id;
use AmeliaBooking\Domain\ValueObjects\Number\Integer\PositiveInteger;
use AmeliaBooking\Domain\ValueObjects\String\Status;

/**
 * Class ReviewFactory
 *
 * @package AmeliaBooking\Domain\Factory\Review
 */
class ReviewFactory
{
    /**
     * @throws InvalidArgumentException
     */
    public static function create(array $data): Review
    {
        $review = new Review();

        if (isset($data['id'])) {
            $review->setId(new Id((int)$data['id']));
        }

        if (isset($data['rating'])) {
            $review->setRating(new PositiveInteger((int)$data['rating']));
        }

        if (array_key_exists('review', $data)) {
            $review->setReview($data['review']);
        }

        if (isset($data['status'])) {
            $review->setStatus(new Status($data['status']));
        }

        if (isset($data['customerBookingId'])) {
            $review->setCustomerBookingId(new Id((int)$data['customerBookingId']));
        }

        if (isset($data['appointmentId'])) {
            $review->setAppointmentId(new Id((int)$data['appointmentId']));
        }

        if (isset($data['customerId'])) {
            $review->setCustomerId(new Id((int)$data['customerId']));
        }

        if (isset($data['providerId'])) {
            $review->setProviderId(new Id((int)$data['providerId']));
        }

        if (isset($data['serviceId'])) {
            $review->setServiceId(new Id((int)$data['serviceId']));
        }

        if (isset($data['categoryId'])) {
            $review->setCategoryId(new Id((int)$data['categoryId']));
        }

        if (array_key_exists('token', $data)) {
            $review->setToken($data['token']);
        }

        if (isset($data['tokenUsed'])) {
            $review->setTokenUsed((bool)$data['tokenUsed']);
        }

        if (isset($data['created'])) {
            $review->setCreated(new DateTimeValue(DateTimeService::getCustomDateTimeObject($data['created'])));
        }

        return $review;
    }
}
