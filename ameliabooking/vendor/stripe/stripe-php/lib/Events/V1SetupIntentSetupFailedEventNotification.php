<?php

// File generated from our OpenAPI spec

namespace AmeliaVendor\Stripe\Events;

/**
 * @property \AmeliaVendor\Stripe\RelatedObject $related_object Object containing the reference to API resource relevant to the event
 */
class V1SetupIntentSetupFailedEventNotification extends \AmeliaVendor\Stripe\V2\Core\EventNotification
{
    const LOOKUP_TYPE = 'v1.setup_intent.setup_failed';
    public $related_object;

    /**
     * Retrieves the full event object from the API. Make an API request on every call.
     *
     * @return V1SetupIntentSetupFailedEvent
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
     * @return \AmeliaVendor\Stripe\SetupIntent
     *
     * @throws \AmeliaVendor\Stripe\Exception\ApiErrorException if the request fails
     */
    public function fetchRelatedObject()
    {
        return parent::fetchRelatedObject();
    }
}
