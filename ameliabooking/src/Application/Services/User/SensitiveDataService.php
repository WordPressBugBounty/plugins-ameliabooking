<?php

namespace AmeliaBooking\Application\Services\User;

use AmeliaBooking\Domain\Entity\Entities;
use AmeliaBooking\Domain\Entity\User\AbstractUser;
use AmeliaBooking\Domain\Services\Permissions\PermissionsService;

/**
 * Reduces providers in API responses to an allowlist of public fields, for callers that are not allowed
 * to see the rest.
 *
 * Stateless on purpose: the walk is a pure function of the payload, so it needs no container
 * and can be applied at the single point every response passes through, Controller::__invoke().
 *
 * @package AmeliaBooking\Application\Services\User
 */
class SensitiveDataService
{
    /**
     * The only provider fields allowed to reach customers, or users without the employee read permission.
     * Anything not listed here is dropped, so newly added provider fields are private by default.
     *
     * @var array
     */
    public static $providerAllowedFields = [
        'id',
        'firstName',
        'lastName',
        'type',
        'status',
        'pictureFullPath',
        'pictureThumbPath',
        'translations',
        'serviceList',
        'eventList',
        'locationId',
        'timeZone',
        'description',
        'badgeId',
        'show',
    ];

    /**
     * Provider schedule fields, additionally allowed only on the calendar page
     *
     * @var array
     */
    public static $providerScheduleFields = [
        'blockTimeList',
        'dayOffList',
        'specialDayList',
        'weekDayList',
    ];

    /**
     * Response keys holding a single provider, or a collection of providers
     *
     * @var array
     */
    private static $providerKeys = [
        'employee',
        'employees',
        'organizer',
        'provider',
        'providers',
        'staff',
    ];

    /**
     * Fields identifying an array as a single provider, instead of a collection of providers
     *
     * @var array
     */
    private static $providerMarkerFields = [
        'id',
        'firstName',
        'lastName',
        'email',
        'type',
    ];

    /**
     * Checks if the given user is allowed to see provider (employee) sensitive data
     *
     * @param AbstractUser|null  $currentUser
     * @param PermissionsService $permissionsService
     *
     * @return bool
     */
    public static function canReadProviderData($currentUser, $permissionsService): bool
    {
        if ($currentUser === null || $currentUser->getType() === AbstractUser::USER_ROLE_CUSTOMER) {
            return false;
        }

        return $permissionsService !== null && $permissionsService->currentUserCanRead(Entities::EMPLOYEES);
    }

    /**
     * Keeps only the allowed fields of a single provider array, preserving their order
     *
     * @param mixed $provider
     * @param bool  $removeSchedule
     *
     * @return mixed
     */
    public static function filterProviderData($provider, bool $removeSchedule = true)
    {
        if (!is_array($provider)) {
            return $provider;
        }

        $allowedFields = $removeSchedule
            ? self::$providerAllowedFields
            : array_merge(self::$providerAllowedFields, self::$providerScheduleFields);

        return array_intersect_key($provider, array_flip($allowedFields));
    }

    /**
     * Filters every provider found in a response payload down to its allowed fields
     *
     * @param mixed $payload
     * @param bool  $removeSchedule
     *
     * @return mixed
     */
    public static function filterProviderDataFromPayload($payload, bool $removeSchedule = true)
    {
        return self::filterProviderDataFromNode($payload, $removeSchedule, false);
    }

    /**
     * Walks a payload node, filtering every provider reached through a provider key
     *
     * @param mixed $node
     * @param bool  $removeSchedule
     * @param bool  $isProviderNode
     *
     * @return mixed
     */
    private static function filterProviderDataFromNode($node, bool $removeSchedule, bool $isProviderNode)
    {
        if (!is_array($node)) {
            return $node;
        }

        if ($isProviderNode && self::isProvider($node)) {
            $node = self::filterProviderData($node, $removeSchedule);

            $isProviderNode = false;
        }

        foreach ($node as $key => $value) {
            if (!is_array($value)) {
                continue;
            }

            $node[$key] = self::filterProviderDataFromNode(
                $value,
                $removeSchedule,
                $isProviderNode || in_array($key, self::$providerKeys, true)
            );
        }

        return $node;
    }

    /**
     * Tells a single provider array apart from a collection of providers
     *
     * @param array $node
     *
     * @return bool
     */
    private static function isProvider($node): bool
    {
        foreach (self::$providerMarkerFields as $field) {
            if (array_key_exists($field, $node)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<mixed> $payload
     *
     * @return array<mixed>
     */
    public static function filterBookedByDataFromPayload(array $payload, int $viewerId): array
    {
        if (self::isBookedByViewerForAnotherCustomer($payload, $viewerId)) {
            $payload['customer'] = self::keepPublicCustomerFields($payload['customer']);

            $payload = self::withoutInfoPhone($payload);
        }

        foreach ($payload as $key => $value) {
            if (!is_array($value)) {
                continue;
            }

            if ($key === 'bookedBy' && isset($value['id']) && (int)$value['id'] !== $viewerId) {
                $payload[$key] = array_intersect_key($value, array_flip(['id', 'firstName', 'lastName']));

                continue;
            }

            $payload[$key] = self::filterBookedByDataFromPayload($value, $viewerId);
        }

        return $payload;
    }

    /**
     * @param array<mixed> $result
     *
     * @return array<mixed>
     */
    public static function filterBookingResultForPublic(array $result, ?int $viewerId): array
    {
        if (
            !isset($result['bookedBy']['id'], $result['customer']['id']) ||
            !array_key_exists('bookable', $result)
        ) {
            return $result;
        }

        if ($viewerId === null || (int)$result['bookedBy']['id'] !== $viewerId) {
            $result['bookedBy'] = self::keepPublicCustomerFields($result['bookedBy']);
        }

        return self::limitCustomerDataInPayload($result, (int)$result['customer']['id']);
    }

    /**
     * @param array<mixed> $payload
     *
     * @return array<mixed>
     */
    private static function limitCustomerDataInPayload(array $payload, int $customerId): array
    {
        foreach ($payload as $key => $value) {
            if (!is_array($value)) {
                continue;
            }

            if ($key === 'customer' && isset($value['id']) && (int)$value['id'] === $customerId) {
                $payload[$key] = self::keepPublicCustomerFields($value);

                continue;
            }

            $payload[$key] = self::limitCustomerDataInPayload($value, $customerId);
        }

        if (isset($payload['customerId']) && (int)$payload['customerId'] === $customerId) {
            $payload = self::withoutInfoPhone($payload);
        }

        return $payload;
    }

    /**
     * @param array<mixed> $node
     */
    private static function isBookedByViewerForAnotherCustomer(array $node, int $viewerId): bool
    {
        $bookerId = $node['bookedById'] ?? ($node['bookedBy']['id'] ?? null);

        return $bookerId !== null &&
            (int)$bookerId === $viewerId &&
            isset($node['customer']) &&
            is_array($node['customer']) &&
            isset($node['customer']['id']) &&
            (int)$node['customer']['id'] !== $viewerId;
    }

    /**
     * @param array<mixed> $node
     *
     * @return array<mixed>
     */
    private static function withoutInfoPhone(array $node): array
    {
        if (!isset($node['info']) || !is_string($node['info'])) {
            return $node;
        }

        $info = json_decode($node['info'], true);

        if (is_array($info) && array_key_exists('phone', $info)) {
            $info['phone'] = null;

            $node['info'] = json_encode($info);
        }

        return $node;
    }

    /**
     * @param array<string, mixed> $customer
     *
     * @return array<string, mixed>
     */
    private static function keepPublicCustomerFields(array $customer): array
    {
        return array_merge(
            array_fill_keys(array_keys($customer), null),
            array_intersect_key(
                $customer,
                array_flip(['id', 'firstName', 'lastName', 'type', 'locale', 'timeZone'])
            )
        );
    }

    /**
     * Strips staff-only fields (internal notes and Zoom host start URL) from a serialized appointment array.
     *
     * @param array<string, mixed> $appointment
     * @param int|null             $onlyBookingId
     *
     * @return array<string, mixed>
     */
    public static function stripStaffAppointmentFields(array $appointment, ?int $onlyBookingId = null): array
    {
        if (array_key_exists('internalNotes', $appointment)) {
            $appointment['internalNotes'] = null;
        }

        if (array_key_exists('note', $appointment)) {
            $appointment['note'] = null;
        }

        if (array_key_exists('zoomHostLink', $appointment)) {
            $appointment['zoomHostLink'] = null;
        }

        if (
            isset($appointment['zoomMeeting']) &&
            is_array($appointment['zoomMeeting']) &&
            array_key_exists('startUrl', $appointment['zoomMeeting'])
        ) {
            $appointment['zoomMeeting']['startUrl'] = null;
        }

        if (
            $onlyBookingId !== null &&
            isset($appointment['bookings']) &&
            is_array($appointment['bookings'])
        ) {
            $appointment['bookings'] = array_values(
                array_filter(
                    $appointment['bookings'],
                    static function ($bookingItem) use ($onlyBookingId): bool {
                        return is_array($bookingItem) &&
                            isset($bookingItem['id']) &&
                            (int)$bookingItem['id'] === $onlyBookingId;
                    }
                )
            );
        }

        return $appointment;
    }
}
