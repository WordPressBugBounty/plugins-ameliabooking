<?php

/**
 * @copyright © Melograno Ventures. All rights reserved.
 * @licence   See LICENCE.md for license details.
 */

declare(strict_types=1);

namespace AmeliaBooking\Infrastructure\WP\MCP\Abilities\Appointment;

use AmeliaBooking\Application\Controller\Booking\Appointment\GetTimeSlotsController;
use AmeliaBooking\Domain\Collection\AbstractCollection;
use AmeliaBooking\Infrastructure\WP\MCP\Abilities\AbstractAmeliaAbility;
use AmeliaBooking\Infrastructure\WP\MCP\Resources\AvailabilityPickerAppResource;
use AmeliaBooking\Infrastructure\WP\MCP\Support\McpApplicationInvoker;
use AmeliaBooking\Infrastructure\WP\MCP\Support\McpDataHelper;
use AmeliaBooking\Infrastructure\WP\MCP\Support\McpPermissions;
use Throwable;
use WP_Error;

class CheckAvailabilityAbility extends AbstractAmeliaAbility
{
    public function getName(): string
    {
        return 'amelia/check-availability';
    }

    protected function getLabel(): string
    {
        return __('Check Availability', 'ameliabooking');
    }

    protected function getDescription(): string
    {
        return __(
            'Use when the user asks when they can book, what slots are free, or what times are available' .
            ' for a service. Returns a compact list of available datetimes. Requires serviceId from amelia/list-services.' .
            ' Defaults to the next 7 days. Ranges longer than 14 days are automatically shortened — pass a specific' .
            ' startDateTime and endDateTime for the window you need.',
            'ameliabooking'
        );
    }

    protected function getCategory(): string
    {
        return self::CATEGORY_READ;
    }

    /**
     * @return array<string, mixed>
     */
    protected function getMcpMeta(): array
    {
        return AvailabilityPickerAppResource::toolMeta();
    }

    /**
     * @return array<string, mixed>
     */
    protected function getInputSchema(): array
    {
        $properties = array(
            'serviceId'     => array(
                'type'        => 'integer',
                'description' => 'Service ID (required). Use amelia/list-services to find IDs.',
            ),
            'startDateTime' => array(
                'type'        => 'string',
                'description' => 'From which date/time to retrieve slots, in YYYY-MM-DD or YYYY-MM-DD HH:mm format. Defaults to now.',
            ),
            'endDateTime'   => array(
                'type'        => 'string',
                'description' => 'Up until which date/time to retrieve slots, in YYYY-MM-DD or YYYY-MM-DD HH:mm format. ' .
                    'Defaults to 7 days after startDateTime. Maximum span is 14 days.',
            ),
        );

        // Always declared so a group request on a lower plan reaches execute() and gets the plan message,
        // instead of a schema error about an unknown property.
        $properties['persons'] = array(
            'type'        => 'integer',
            'minimum'     => 1,
            'description' => McpPermissions::isStarterAvailable()
                ? 'Number of persons. Default: 1'
                : 'Number of persons. Only 1 is available on the current Amelia plan; group appointments need a higher plan.',
        );

        $properties['providerIds'] = array(
            'type'        => 'array',
            'items'       => array('type' => 'integer'),
            'description' => 'Filter by specific employee IDs. Use amelia/list-employees to find IDs.',
        );

        if (McpPermissions::isLocationsAvailable()) {
            $properties['locationId'] = array(
                'type'        => 'integer',
                'description' => 'Filter by location ID. Use amelia/list-locations to find IDs.',
            );
        }

        $properties['serviceDuration']      = array(
            'type'        => 'integer',
            'description' => 'Override the service duration in seconds.',
        );
        $properties['excludeAppointmentId'] = array(
            'type'        => 'integer',
            'description' => 'Exclude this appointment ID from calculations (used when rescheduling; enables direct reschedule from the slot picker).',
        );
        $properties['customerId']           = array(
            'type'        => 'integer',
            'minimum'     => 1,
            'description' => 'Optional customer ID when checking slots for a known customer (enables direct booking confirmation from the slot picker).',
        );

        if (McpPermissions::isExtrasAvailable()) {
            $properties['extras'] = array(
                'type'        => 'array',
                'items'       => array(
                    'type'       => 'object',
                    'properties' => array(
                        'id'       => array('type' => 'integer'),
                        'quantity' => array('type' => 'integer', 'minimum' => 1),
                    ),
                    'required'   => array('id', 'quantity'),
                ),
                'description' => 'Extras to include in slot calculation.',
            );
        }

        $properties['language'] = AvailabilityPickerAppResource::languageSchemaProperty();

        return array(
            'type'                 => 'object',
            'properties'           => $properties,
            'required'             => array('serviceId'),
            'additionalProperties' => false,
        );
    }

    /**
     * @return array<string, mixed>
     */
    protected function getOutputSchema(): array
    {
        $properties = array(
            'serviceId'                    => array('type' => 'integer'),
            'serviceName'                  => array('type' => 'string', 'description' => 'Name of the requested service'),
            'customerId'                   => array('type' => array('integer', 'null')),
            'excludeAppointmentId'         => array('type' => array('integer', 'null')),
            'excludeAppointmentProviderId' => array('type' => array('integer', 'null')),
            'persons'                      => array('type' => 'integer', 'description' => 'Number of persons checked'),
            'minCapacity'                  => array('type' => 'integer', 'description' => 'Service minimum capacity per booking'),
            'maxCapacity'                  => array('type' => 'integer', 'description' => 'Service maximum capacity per booking'),
            'minimum'                      => array('type' => 'string', 'description' => 'Earliest bookable datetime in YYYY-MM-DD HH:mm format'),
            'maximum'                      => array('type' => 'string', 'description' => 'Latest bookable datetime in YYYY-MM-DD HH:mm format'),
            'duration'                     => array('type' => 'integer', 'description' => 'Computed service duration in minutes'),
        );

        if (McpPermissions::isLocationsAvailable()) {
            $properties['locationId'] = array('type' => array('integer', 'null'));
            $properties['locations']  = array(
                'type'        => 'array',
                'description' => 'Visible locations available for filtering.',
                'items'       => array(
                    'type'       => 'object',
                    'properties' => array(
                        'id'   => array('type' => 'integer'),
                        'name' => array('type' => 'string'),
                    ),
                ),
            );
        }

        $properties['providers'] = array(
            'type'        => 'array',
            'description' => 'Providers referenced in the returned slots.',
            'items'       => array(
                'type'       => 'object',
                'properties' => array(
                    'id'   => array('type' => 'integer'),
                    'name' => array('type' => 'string'),
                ),
            ),
        );
        $properties['slots']     = array(
            'type'        => 'array',
            'description' => 'Available slots as a flat list of date, time, and provider IDs.',
            'items'       => array(
                'type'       => 'object',
                'properties' => array(
                    'date'        => array('type' => 'string', 'description' => 'YYYY-MM-DD'),
                    'time'        => array('type' => 'string', 'description' => 'HH:mm'),
                    'providerIds' => array(
                        'type'  => 'array',
                        'items' => array('type' => 'integer'),
                    ),
                ),
            ),
        );

        return array(
            'type'       => 'object',
            'properties' => $properties,
        );
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>|WP_Error
     */
    public function execute(array $input)
    {
        $serviceId = isset($input['serviceId']) ? (int) $input['serviceId'] : 0;
        if ($serviceId <= 0) {
            return new WP_Error(
                'amelia_invalid_request',
                __('serviceId is required.', 'ameliabooking'),
                array('status' => 400)
            );
        }

        if (isset($input['persons']) && (int) $input['persons'] > 1 && !McpPermissions::isStarterAvailable()) {
            return new WP_Error(
                'amelia_feature_unavailable',
                __('Group appointments for multiple persons are not available in your current Amelia plan.', 'ameliabooking'),
                array('status' => 403)
            );
        }

        $services = McpApplicationInvoker::getContainer()
            ->get('domain.bookable.service.repository')
            ->getAllArrayIndexedById(array($serviceId));

        if (!$services->keyExists($serviceId)) {
            return new WP_Error(
                'amelia_not_found',
                __('Service not found. Use amelia/list-services to find valid IDs.', 'ameliabooking'),
                array('status' => 404)
            );
        }

        $serviceItem = $services->getItem($serviceId);
        $serviceArr  = is_object($serviceItem) && method_exists($serviceItem, 'toArray')
            ? $serviceItem->toArray()
            : (is_array($serviceItem) ? $serviceItem : array());
        $minCapacity = isset($serviceArr['minCapacity']) ? max(1, McpDataHelper::toInt($serviceArr['minCapacity'])) : 1;
        $maxCapacity = isset($serviceArr['maxCapacity']) ? max($minCapacity, McpDataHelper::toInt($serviceArr['maxCapacity'])) : $minCapacity;
        $rawPersons  = isset($input['persons']) ? (int) $input['persons'] : $minCapacity;
        $persons     = max($minCapacity, min($maxCapacity, $rawPersons));

        $range  = McpDataHelper::clampRange(
            !empty($input['startDateTime']) && is_string($input['startDateTime']) ? $input['startDateTime'] : null,
            !empty($input['endDateTime']) && is_string($input['endDateTime']) ? $input['endDateTime'] : null,
            McpDataHelper::AVAILABILITY_DEFAULT_DAYS,
            McpDataHelper::AVAILABILITY_MAX_DAYS,
            true
        );
        $params = array(
            'serviceId'     => $serviceId,
            'persons'       => $persons,
            'startDateTime' => $range[0],
            'endDateTime'   => $range[1],
        );

        if (!empty($input['providerIds'])) {
            $params['providerIds'] = array_map('intval', (array) $input['providerIds']);
        }
        if (!empty($input['locationId'])) {
            if (!McpPermissions::isLocationsAvailable()) {
                return new WP_Error(
                    'amelia_feature_unavailable',
                    __('Locations are not available in your current Amelia plan.', 'ameliabooking'),
                    array('status' => 403)
                );
            }
            $params['locationId'] = (int) $input['locationId'];
        }
        if (!empty($input['serviceDuration'])) {
            $params['serviceDuration'] = (int) $input['serviceDuration'];
        }
        $excludeAppointmentId         = !empty($input['excludeAppointmentId']) ? (int) $input['excludeAppointmentId'] : null;
        $excludeAppointmentProviderId = null;
        if ($excludeAppointmentId !== null) {
            $params['excludeAppointmentId'] = $excludeAppointmentId;
            $excludeAppointmentProviderId   = self::resolveAppointmentProviderId($excludeAppointmentId);
        }
        if (!empty($input['extras'])) {
            if (!McpPermissions::isExtrasAvailable()) {
                return new WP_Error(
                    'amelia_feature_unavailable',
                    __('Service extras are not available or enabled in your current Amelia setup.', 'ameliabooking'),
                    array('status' => 403)
                );
            }
            $params['extras'] = wp_json_encode($input['extras']);
        }

        $data = McpApplicationInvoker::invoke(
            GetTimeSlotsController::class,
            $params,
            array(),
            'GET'
        );

        if ($data instanceof WP_Error) {
            return $data;
        }

        $data        = is_array($data) ? $data : array();
        $serviceName = isset($serviceArr['name']) ? McpDataHelper::toString($serviceArr['name']) : '';

        $duration = !empty($data['duration']) ? (int) $data['duration'] : 0;
        if ($duration <= 0 && !empty($input['serviceDuration'])) {
            $duration = (int) round(((int) $input['serviceDuration']) / 60);
        }
        if ($duration <= 0 && !empty($serviceArr['duration'])) {
            $duration = (int) round(((int) $serviceArr['duration']) / 60);
        }

        $flatSlots = self::flattenAvailabilitySlots(
            isset($data['slots']) ? $data['slots'] : array()
        );

        $result = array(
            'serviceId'                    => $serviceId,
            'serviceName'                  => $serviceName,
            'customerId'                   => !empty($input['customerId']) ? (int) $input['customerId'] : null,
            'excludeAppointmentId'         => $excludeAppointmentId,
            'excludeAppointmentProviderId' => $excludeAppointmentProviderId,
            'persons'                      => (int) $params['persons'],
            'minCapacity'                  => $minCapacity,
            'maxCapacity'                  => $maxCapacity,
            'minimum'                      => isset($data['minimum']) ? (string) $data['minimum'] : $range[0],
            'maximum'                      => isset($data['maximum']) ? (string) $data['maximum'] : $range[1],
            'duration'                     => $duration,
        );

        if (McpPermissions::isLocationsAvailable()) {
            $result['locationId'] = isset($params['locationId']) ? (int) $params['locationId'] : null;
            $result['locations']  = self::resolveVisibleLocations();
        }

        $result['providers'] = self::resolveProvidersForSlots($flatSlots);
        $result['slots']     = $flatSlots;

        return $result;
    }

    /**
     * @return array<int, array{id: int, name: string}>
     */
    private static function resolveVisibleLocations(): array
    {
        if (!McpPermissions::isLocationsAvailable()) {
            return array();
        }
        if (McpPermissions::isAuthorizedAmeliaUser() && !McpPermissions::canReadLocations()) {
            return array();
        }

        try {
            $container = McpApplicationInvoker::getContainer();
            if (!$container->has('domain.locations.repository')) {
                return array();
            }

            $collection = $container->get('domain.locations.repository')->getAllOrderedByName();
            $items      = $collection instanceof AbstractCollection
                ? $collection->toArray()
                : (is_array($collection) ? $collection : array());

            $locations = array();
            foreach ($items as $item) {
                if (!is_array($item) || empty($item['id'])) {
                    continue;
                }
                $status = isset($item['status']) ? McpDataHelper::toString($item['status'], 'visible') : 'visible';
                if ($status === 'hidden' || $status === 'disabled') {
                    continue;
                }
                $name = isset($item['name']) ? trim(McpDataHelper::toString($item['name'])) : '';
                if ($name === '') {
                    continue;
                }
                $locations[] = array(
                    'id'   => (int) $item['id'],
                    'name' => $name,
                );
            }

            return $locations;
        } catch (Throwable $e) {
            return array();
        }
    }

    private static function resolveAppointmentProviderId(int $appointmentId): ?int
    {
        try {
            $repo        = McpApplicationInvoker::getContainer()->get('domain.booking.appointment.repository');
            $appointment = $repo->getById($appointmentId);
            if (is_object($appointment) && method_exists($appointment, 'getProviderId')) {
                $providerId = $appointment->getProviderId();
                if (is_object($providerId) && method_exists($providerId, 'getValue')) {
                    $id = (int) $providerId->getValue();
                    return $id > 0 ? $id : null;
                }
            }
        } catch (\Throwable $e) {
            // Fall back cleanly if the appointment cannot be resolved.
        }

        return null;
    }

    /**
     * @param array<int, array{date: string, time: string, providerIds: array<int, int>}> $slots
     * @return array<int, array{id: int, name: string}>
     */
    private static function resolveProvidersForSlots(array $slots): array
    {
        $idMap = array();
        foreach ($slots as $slot) {
            foreach ($slot['providerIds'] as $pid) {
                if ($pid > 0) {
                    $idMap[$pid] = true;
                }
            }
        }

        if (empty($idMap)) {
            return array();
        }

        try {
            $repo = McpApplicationInvoker::getContainer()->get('domain.users.providers.repository');
            if (!is_object($repo) || !method_exists($repo, 'getByIds')) {
                return array();
            }

            $collection = $repo->getByIds(array_keys($idMap));
            $items      = is_object($collection) && method_exists($collection, 'toArray')
                ? $collection->toArray()
                : (is_array($collection) ? $collection : array());

            $providers = array();
            foreach ($items as $item) {
                if (!is_array($item) || empty($item['id'])) {
                    continue;
                }
                $first = isset($item['firstName']) ? trim(McpDataHelper::toString($item['firstName'])) : '';
                $last  = isset($item['lastName']) ? trim(McpDataHelper::toString($item['lastName'])) : '';
                $name  = trim($first . ' ' . $last);
                if ($name === '') {
                    continue;
                }
                $providers[] = array(
                    'id'   => (int) $item['id'],
                    'name' => $name,
                );
            }

            return $providers;
        } catch (Throwable $e) {
            return array();
        }
    }

    public function checkPermission(): bool
    {
        return McpPermissions::canCheckAvailability();
    }

    /**
     * @param mixed $slots
     * @return array<int, array{date: string, time: string, providerIds: array<int, int>}>
     */
    public static function flattenAvailabilitySlots($slots): array
    {
        $flat = array();
        if (!is_array($slots)) {
            return $flat;
        }

        foreach ($slots as $date => $times) {
            if (!is_array($times)) {
                continue;
            }

            foreach ($times as $time => $groups) {
                $ids = array();
                foreach ((array) $groups as $group) {
                    if (is_array($group) && isset($group[0])) {
                        $ids[] = (int) $group[0];
                    } elseif (is_numeric($group)) {
                        $ids[] = (int) $group;
                    }
                }

                $flat[] = array(
                    'date'        => (string) $date,
                    'time'        => (string) $time,
                    'providerIds' => array_values(array_unique($ids)),
                );
            }
        }

        return $flat;
    }
}
