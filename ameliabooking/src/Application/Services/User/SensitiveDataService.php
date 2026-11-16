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
}
