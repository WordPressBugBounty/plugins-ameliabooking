<?php

// File generated from our OpenAPI spec

namespace AmeliaVendor\Stripe\Events;

/**
 * @property \AmeliaVendor\Stripe\RelatedSingletonObject $related_object Object containing the reference to API resource relevant to the event
 */
class V1CustomerDiscountUpdatedEventNotification extends \AmeliaVendor\Stripe\V2\Core\EventNotification
{
    const LOOKUP_TYPE = 'v1.customer.discount.updated';
    const RELATED_OBJECT_CLASS = \AmeliaVendor\Stripe\RelatedSingletonObject::class;
    public $related_object;

    /**
     * Retrieves the full event object from the API. Make an API request on every call.
     *
     * @return V1CustomerDiscountUpdatedEvent
     *
     * @throws \AmeliaVendor\Stripe\Exception\ApiErrorException if the request fails
     */
    public function fetchEvent()
    {
        return parent::fetchEvent();
    }

    /**
     * Retrieves the related object from the API. Make an API request on every call.
     *
     * @return \AmeliaVendor\Stripe\Discount
     *
     * @throws \AmeliaVendor\Stripe\Exception\ApiErrorException if the request fails
     */
    public function fetchRelatedObject()
    {
        return parent::fetchRelatedObject();
    }
}
