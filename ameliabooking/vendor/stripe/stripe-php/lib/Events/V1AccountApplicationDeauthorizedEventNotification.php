<?php

// File generated from our OpenAPI spec

namespace AmeliaVendor\Stripe\Events;

class V1AccountApplicationDeauthorizedEventNotification extends \AmeliaVendor\Stripe\V2\Core\EventNotification
{
    const LOOKUP_TYPE = 'v1.account.application.deauthorized';

    /**
     * Retrieves the full event object from the API. Make an API request on every call.
     *
     * @return V1AccountApplicationDeauthorizedEvent
     *
     * @throws \AmeliaVendor\Stripe\Exception\ApiErrorException if the request fails
     */
    public function fetchEvent()
    {
        return parent::fetchEvent();
    }
}
