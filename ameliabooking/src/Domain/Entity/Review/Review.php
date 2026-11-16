<?php

/**
 * @copyright © Melograno Ventures. All rights reserved.
 * @licence   See LICENCE.md for license details.
 */

namespace AmeliaBooking\Domain\Entity\Review;

use AmeliaBooking\Domain\Common\Exceptions\InvalidArgumentException;
use AmeliaBooking\Domain\ValueObjects\DateTime\DateTimeValue;
use AmeliaBooking\Domain\ValueObjects\Number\Integer\Id;
use AmeliaBooking\Domain\ValueObjects\Number\Integer\PositiveInteger;
use AmeliaBooking\Domain\ValueObjects\String\Status;

/**
 * Class Review
 *
 * @package AmeliaBooking\Domain\Entity\Review
 */
class Review
{
    private ?Id $id = null;

    private ?PositiveInteger $rating = null;

    private ?string $review = null;

    private ?Status $status = null;

    private ?Id $customerBookingId = null;

    private ?Id $appointmentId = null;

    private ?Id $customerId = null;

    private ?Id $providerId = null;

    private ?Id $serviceId = null;

    private ?Id $categoryId = null;

    private ?string $token = null;

    private ?bool $tokenUsed = null;

    private ?DateTimeValue $created = null;

    public function getId(): ?Id
    {
        return $this->id;
    }

    public function setId(Id $id): void
    {
        $this->id = $id;
    }

    public function getRating(): ?PositiveInteger
    {
        return $this->rating;
    }

    public function setRating(?PositiveInteger $rating): void
    {
        if ($rating !== null && $rating->getValue() > 5) {
            throw new InvalidArgumentException('Rating must be between 1 and 5');
        }

        $this->rating = $rating;
    }

    public function getReview(): ?string
    {
        return $this->review;
    }

    public function setReview(?string $review): void
    {
        $this->review = $review;
    }

    public function getStatus(): ?Status
    {
        return $this->status;
    }

    public function setStatus(Status $status): void
    {
        $this->status = $status;
    }

    public function getCustomerBookingId(): ?Id
    {
        return $this->customerBookingId;
    }

    public function setCustomerBookingId(Id $customerBookingId): void
    {
        $this->customerBookingId = $customerBookingId;
    }

    public function getAppointmentId(): ?Id
    {
        return $this->appointmentId;
    }

    public function setAppointmentId(Id $appointmentId): void
    {
        $this->appointmentId = $appointmentId;
    }

    public function getCustomerId(): ?Id
    {
        return $this->customerId;
    }

    public function setCustomerId(Id $customerId): void
    {
        $this->customerId = $customerId;
    }

    public function getProviderId(): ?Id
    {
        return $this->providerId;
    }

    public function setProviderId(Id $providerId): void
    {
        $this->providerId = $providerId;
    }

    public function getServiceId(): ?Id
    {
        return $this->serviceId;
    }

    public function setServiceId(Id $serviceId): void
    {
        $this->serviceId = $serviceId;
    }

    public function getCategoryId(): ?Id
    {
        return $this->categoryId;
    }

    public function setCategoryId(Id $categoryId): void
    {
        $this->categoryId = $categoryId;
    }

    public function getToken(): ?string
    {
        return $this->token;
    }

    public function setToken(?string $token): void
    {
        $this->token = $token;
    }

    public function getTokenUsed(): ?bool
    {
        return $this->tokenUsed;
    }

    public function setTokenUsed(bool $tokenUsed): void
    {
        $this->tokenUsed = $tokenUsed;
    }

    public function getCreated(): ?DateTimeValue
    {
        return $this->created;
    }

    public function setCreated(DateTimeValue $created): void
    {
        $this->created = $created;
    }

    public function toArray(): array
    {
        return [
            'id'                => $this->getId() ? $this->getId()->getValue() : null,
            'rating'            => $this->getRating() ? $this->getRating()->getValue() : null,
            'review'            => $this->getReview(),
            'status'            => $this->getStatus() ? $this->getStatus()->getValue() : null,
            'customerBookingId' => $this->getCustomerBookingId() ? $this->getCustomerBookingId()->getValue() : null,
            'appointmentId'     => $this->getAppointmentId() ? $this->getAppointmentId()->getValue() : null,
            'customerId'        => $this->getCustomerId() ? $this->getCustomerId()->getValue() : null,
            'providerId'        => $this->getProviderId() ? $this->getProviderId()->getValue() : null,
            'serviceId'         => $this->getServiceId() ? $this->getServiceId()->getValue() : null,
            'categoryId'        => $this->getCategoryId() ? $this->getCategoryId()->getValue() : null,
            'token'             => $this->getToken(),
            'tokenUsed'         => $this->getTokenUsed(),
            'created'           => $this->getCreated() ? $this->getCreated()->getValue()->format('Y-m-d H:i:s') : null,
        ];
    }
}
