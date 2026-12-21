<?php

/**
 * @copyright © Melograno Ventures. All rights reserved.
 * @licence   See LICENCE.md for license details.
 */

declare(strict_types=1);

namespace AmeliaBooking\Infrastructure\WP\MCP\Abilities\Employee;

use AmeliaBooking\Application\Controller\User\Provider\UpdateProviderController;
use AmeliaBooking\Domain\Collection\AbstractCollection;
use AmeliaBooking\Domain\Entity\User\Provider;
use AmeliaBooking\Infrastructure\Common\Exceptions\NotFoundException;
use AmeliaBooking\Infrastructure\WP\MCP\Abilities\AbstractAmeliaAbility;
use AmeliaBooking\Infrastructure\WP\MCP\Support\McpApplicationInvoker;
use AmeliaBooking\Infrastructure\WP\MCP\Support\McpDataHelper;
use AmeliaBooking\Infrastructure\WP\MCP\Support\McpPermissions;
use DateTimeZone;
use Throwable;
use WP_Error;

class UpdateEmployeeAbility extends AbstractAmeliaAbility
{
    public function getName(): string
    {
        return 'amelia/update-employee';
    }

    protected function getLabel(): string
    {
        return __('Update Employee Profile', 'ameliabooking');
    }

    protected function getDescription(): string
    {
        return __(
            'Use when the user wants to update an employee profile (name, email, phone, bio/description,'
            . ' assigned services, location, timezone, or visibility).'
            . ' Only pass the fields that should change — existing working hours, days off, and omitted fields'
            . ' are preserved automatically. Confirm changes with the user before calling.',
            'ameliabooking'
        );
    }

    protected function getCategory(): string
    {
        return self::CATEGORY_WRITE;
    }

    protected function isIdempotent(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    protected function getInputSchema(): array
    {
        $properties              = array();
        $isAuthenticatedProvider = get_current_user_id() > 0 && McpPermissions::isProvider();

        if (McpPermissions::isMultipleEmployeesAvailable() && !$isAuthenticatedProvider) {
            $properties['employeeId'] = array(
                'type'        => 'integer',
                'minimum'     => 1,
                'description' => 'Employee/provider ID to update (use amelia/list-employees to find IDs; '
                    . 'defaults to your own ID when logged in as an employee).',
            );
        }

        $properties['firstName']   = array(
            'type'        => 'string',
            'description' => 'Updated first name.',
        );
        $properties['lastName']    = array(
            'type'        => 'string',
            'description' => 'Updated last name.',
        );
        $properties['email']       = array(
            'type'        => 'string',
            'description' => 'Updated unique email address.',
        );
        $properties['phone']       = array(
            'type'        => 'string',
            'description' => 'Updated phone number (pass "" to clear).',
        );
        $properties['description'] = array(
            'type'        => 'string',
            'description' => 'Updated public employee bio/description (pass "" to clear).',
        );

        if (!$isAuthenticatedProvider) {
            $properties['note'] = array(
                'type'        => 'string',
                'description' => 'Updated internal admin note (pass "" to clear).',
            );
            if (McpPermissions::isStarterAvailable()) {
                $properties['show'] = array(
                    'type'        => 'boolean',
                    'description' => 'Whether to display this employee on frontend booking forms.',
                );
            }
        }

        if (!$isAuthenticatedProvider || McpPermissions::canConfigureServices()) {
            $properties['serviceIds'] = array(
                'type'        => 'array',
                'items'       => array('type' => 'integer'),
                'description' => 'Complete updated list of service IDs delivered by this employee '
                    . '(existing custom service prices/capacities are preserved for kept services).',
            );
        }

        if (McpPermissions::isLocationsAvailable() && !$isAuthenticatedProvider) {
            $properties['locationId'] = array(
                'type'        => 'integer',
                'minimum'     => 0,
                'description' => 'Updated primary location ID (pass 0 to clear).',
            );
        }

        if (McpPermissions::isTimezonesAvailable()) {
            $properties['timeZone'] = array(
                'type'        => 'string',
                'description' => 'Updated IANA timezone (e.g. "Europe/Belgrade", or pass "" to revert to site timezone).',
            );
        }

        return array(
            'type'                 => 'object',
            'properties'           => $properties,
            'additionalProperties' => false,
        );
    }

    /**
     * @return array<string, mixed>
     */
    protected function getOutputSchema(): array
    {
        return array(
            'type'       => 'object',
            'properties' => array(
                'user'          => array(
                    'type'       => 'object',
                    'properties' => array(
                        'id'                 => array('type' => 'integer'),
                        'firstName'          => array('type' => 'string'),
                        'lastName'           => array('type' => 'string'),
                        'email'              => array('type' => array('string', 'null')),
                        'phone'              => array('type' => array('string', 'null')),
                        'status'             => array('type' => 'string'),
                        'show'               => array('type' => 'boolean'),
                        'locationId'         => array('type' => array('integer', 'null')),
                        'timeZone'           => array('type' => array('string', 'null')),
                        'description'        => array('type' => array('string', 'null')),
                        'assignedServiceIds' => array(
                            'type'  => 'array',
                            'items' => array('type' => 'integer'),
                        ),
                    ),
                ),
                'updatedFields' => array(
                    'type'  => 'array',
                    'items' => array('type' => 'string'),
                ),
            ),
        );
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>|WP_Error
     */
    public function execute(array $input)
    {
        $resolvedId = UpdateEmployeeScheduleAbility::resolveTargetEmployeeId(
            isset($input['employeeId']) ? $input['employeeId'] : null
        );
        if ($resolvedId instanceof WP_Error) {
            return $resolvedId;
        }

        $isProvider = McpPermissions::isProvider();

        if ($isProvider && (array_key_exists('note', $input) || array_key_exists('show', $input))) {
            return new WP_Error(
                'amelia_forbidden',
                __('Employees cannot modify internal admin notes or visibility settings.', 'ameliabooking'),
                array('status' => 403)
            );
        }

        if (array_key_exists('show', $input) && !McpPermissions::isStarterAvailable()) {
            return new WP_Error(
                'amelia_feature_unavailable',
                __('Employee frontend visibility toggles are not available in your current Amelia plan.', 'ameliabooking'),
                array('status' => 403)
            );
        }

        if (array_key_exists('serviceIds', $input) && !McpPermissions::canConfigureServices()) {
            return new WP_Error(
                'amelia_forbidden',
                __('You are not allowed to configure employee services.', 'ameliabooking'),
                array('status' => 403)
            );
        }

        if (array_key_exists('locationId', $input)) {
            if (!McpPermissions::isLocationsAvailable()) {
                return new WP_Error(
                    'amelia_feature_unavailable',
                    __('Locations are not available in your current Amelia plan.', 'ameliabooking'),
                    array('status' => 403)
                );
            }
            if ($isProvider) {
                return new WP_Error(
                    'amelia_forbidden',
                    __('Employees cannot reassign their primary location.', 'ameliabooking'),
                    array('status' => 403)
                );
            }
        }

        if (array_key_exists('timeZone', $input) && !McpPermissions::isTimezonesAvailable()) {
            return new WP_Error(
                'amelia_feature_unavailable',
                __('Employee timezones are not available or enabled in your current Amelia setup.', 'ameliabooking'),
                array('status' => 403)
            );
        }

        $container  = McpApplicationInvoker::getContainer();
        $providerAS = $container->get('application.user.provider.service');

        try {
            $oldUser = $providerAS->getProviderWithServicesAndSchedule($resolvedId);
            if (!$oldUser instanceof Provider) {
                throw new NotFoundException('Provider not found');
            }
        } catch (Throwable $e) {
            return new WP_Error(
                'amelia_not_found',
                sprintf(
                    /* translators: %d: employee ID */
                    __('Employee ID %d not found. Use amelia/list-employees to find valid IDs.', 'ameliabooking'),
                    $resolvedId
                ),
                array('status' => 404)
            );
        }

        $basePayload = $oldUser->toArray();
        // Omit schedule and day-off lists so UpdateProviderCommandHandler preserves live DB values.
        unset($basePayload['weekDayList'], $basePayload['specialDayList'], $basePayload['dayOffList']);

        $resolvedNewServices = null;
        if (array_key_exists('serviceIds', $input)) {
            $resolvedNewServices = self::resolveMergedServiceList(
                isset($basePayload['serviceList']) && is_array($basePayload['serviceList'])
                    ? $basePayload['serviceList']
                    : array(),
                $input['serviceIds']
            );
            if ($resolvedNewServices instanceof WP_Error) {
                return $resolvedNewServices;
            }
        }

        if (array_key_exists('locationId', $input)) {
            $candidateLocId = McpDataHelper::toInt($input['locationId'], -1);
            if ($candidateLocId < 0) {
                return new WP_Error(
                    'amelia_invalid_employee',
                    __('locationId must be 0 or a positive integer.', 'ameliabooking'),
                    array('status' => 400)
                );
            }
            if ($candidateLocId > 0) {
                try {
                    $loc = $container->get('domain.locations.repository')->getById($candidateLocId);
                    if (!$loc) {
                        throw new NotFoundException('Location not found');
                    }
                } catch (Throwable $e) {
                    return new WP_Error(
                        'amelia_not_found',
                        sprintf(
                            /* translators: %d: location ID */
                            __('Location ID %d not found. Use amelia/list-locations to find valid IDs.', 'ameliabooking'),
                            $candidateLocId
                        ),
                        array('status' => 404)
                    );
                }
            }
        }

        $merged = self::mergeEmployeeUpdatePayload($basePayload, $input, $resolvedNewServices);
        if ($merged instanceof WP_Error) {
            return $merged;
        }

        $data = McpApplicationInvoker::invoke(
            UpdateProviderController::class,
            $merged['payload'],
            array('id' => $resolvedId)
        );

        if ($data instanceof WP_Error) {
            return $data;
        }

        $data        = is_array($data) ? $data : array();
        $updatedUser = isset($data['user']) && is_array($data['user']) ? $data['user'] : $merged['payload'];

        return array(
            'user'          => self::projectUpdatedEmployee($updatedUser, $resolvedId),
            'updatedFields' => $merged['updatedFields'],
        );
    }

    public function checkPermission(): bool
    {
        return McpPermissions::canUpdateEmployeeProfile();
    }

    /**
     * @param array<string, mixed>                  $basePayload
     * @param array<string, mixed>                  $input
     * @param array<int, array<string, mixed>>|null $resolvedServiceList
     * @return array{payload: array<string, mixed>, updatedFields: array<int, string>}|WP_Error
     */
    public static function mergeEmployeeUpdatePayload(
        array $basePayload,
        array $input,
        ?array $resolvedServiceList = null
    ) {
        $payload       = $basePayload;
        $updatedFields = array();

        if (array_key_exists('firstName', $input)) {
            $firstName = sanitize_text_field(trim(McpDataHelper::toString($input['firstName'])));
            if ($firstName === '') {
                return new WP_Error(
                    'amelia_invalid_employee',
                    __('firstName cannot be empty.', 'ameliabooking'),
                    array('status' => 400)
                );
            }
            $payload['firstName'] = $firstName;
            $updatedFields[]      = 'firstName';
        }

        if (array_key_exists('lastName', $input)) {
            $lastName = sanitize_text_field(trim(McpDataHelper::toString($input['lastName'])));
            if ($lastName === '') {
                return new WP_Error(
                    'amelia_invalid_employee',
                    __('lastName cannot be empty.', 'ameliabooking'),
                    array('status' => 400)
                );
            }
            $payload['lastName'] = $lastName;
            $updatedFields[]     = 'lastName';
        }

        if (array_key_exists('email', $input)) {
            $email = sanitize_email(trim(McpDataHelper::toString($input['email'])));
            if ($email === '' || !is_email($email)) {
                return new WP_Error(
                    'amelia_invalid_email',
                    __('Valid email address is required.', 'ameliabooking'),
                    array('status' => 400)
                );
            }
            $payload['email'] = $email;
            $updatedFields[]  = 'email';
        }

        if (array_key_exists('phone', $input)) {
            $phone            = sanitize_text_field(trim(McpDataHelper::toString($input['phone'])));
            $payload['phone'] = $phone;
            if ($phone === '') {
                $payload['countryPhoneIso'] = null;
            }
            $updatedFields[] = 'phone';
        }

        if (array_key_exists('description', $input)) {
            $payload['description'] = sanitize_textarea_field(McpDataHelper::toString($input['description']));
            $updatedFields[]        = 'description';
        }

        if (array_key_exists('note', $input)) {
            $payload['note'] = sanitize_textarea_field(McpDataHelper::toString($input['note']));
            $updatedFields[] = 'note';
        }

        if (array_key_exists('show', $input)) {
            if (!McpPermissions::isStarterAvailable()) {
                return new WP_Error(
                    'amelia_feature_unavailable',
                    __('Employee frontend visibility toggles are not available in your current Amelia plan.', 'ameliabooking'),
                    array('status' => 403)
                );
            }
            $payload['show'] = McpDataHelper::toBool($input['show'], true);
            $updatedFields[] = 'show';
        }

        if ($resolvedServiceList !== null) {
            $payload['serviceList'] = $resolvedServiceList;
            $updatedFields[]        = 'serviceIds';
        }

        if (array_key_exists('locationId', $input)) {
            $locId                 = McpDataHelper::toInt($input['locationId'], 0);
            $payload['locationId'] = $locId > 0 ? $locId : null;
            $updatedFields[]       = 'locationId';
        }

        if (array_key_exists('timeZone', $input)) {
            $tzRaw = sanitize_text_field(trim(McpDataHelper::toString($input['timeZone'])));
            if ($tzRaw !== '' && !in_array($tzRaw, DateTimeZone::listIdentifiers(), true)) {
                return new WP_Error(
                    'amelia_invalid_timezone',
                    sprintf(
                        /* translators: %s: invalid timezone identifier */
                        __('Invalid IANA timeZone "%s". Example valid value: "Europe/Belgrade".', 'ameliabooking'),
                        $tzRaw
                    ),
                    array('status' => 400)
                );
            }
            $payload['timeZone'] = $tzRaw !== '' ? $tzRaw : null;
            $updatedFields[]     = 'timeZone';
        }

        if ($updatedFields === array()) {
            return new WP_Error(
                'amelia_empty_update',
                __('Provide at least one employee field to update.', 'ameliabooking'),
                array('status' => 400)
            );
        }

        return array(
            'payload'       => $payload,
            'updatedFields' => $updatedFields,
        );
    }

    /**
     * Preserve existing provider-specific service pricing/capacity for kept services,
     * while loading defaults from ServiceRepository for newly added service IDs.
     *
     * @param array<int|string, mixed> $existingServiceList
     * @param mixed                    $rawServiceIds
     * @return array<int, array<string, mixed>>|WP_Error
     */
    private static function resolveMergedServiceList(array $existingServiceList, $rawServiceIds)
    {
        if (!is_array($rawServiceIds)) {
            return new WP_Error(
                'amelia_invalid_employee',
                __('serviceIds must be an array of positive integer service IDs.', 'ameliabooking'),
                array('status' => 400)
            );
        }

        foreach ($rawServiceIds as $rawId) {
            if (!is_numeric($rawId) || (int) $rawId <= 0) {
                return new WP_Error(
                    'amelia_invalid_employee',
                    __('Every entry in serviceIds must be a positive integer service ID.', 'ameliabooking'),
                    array('status' => 400)
                );
            }
        }

        $requestedIds = McpDataHelper::toPositiveIntList($rawServiceIds);
        if ($requestedIds === array()) {
            return array();
        }

        $existingById = array();
        foreach ($existingServiceList as $svc) {
            if (is_array($svc) && isset($svc['id'])) {
                $existingById[McpDataHelper::toInt($svc['id'])] = $svc;
            }
        }

        $missingIds = array();
        foreach ($requestedIds as $id) {
            if (!isset($existingById[$id])) {
                $missingIds[] = $id;
            }
        }

        $loadedNew = array();
        if ($missingIds !== array()) {
            $serviceRepo = McpApplicationInvoker::getContainer()->get('domain.bookable.service.repository');
            $found       = $serviceRepo->getAllArrayIndexedById($missingIds);
            $foundArray  = $found instanceof AbstractCollection ? $found->toArray() : array();

            foreach ($missingIds as $missingId) {
                if (!isset($foundArray[$missingId])) {
                    return new WP_Error(
                        'amelia_not_found',
                        sprintf(
                            /* translators: %d: service ID */
                            __('Service ID %d not found. Use amelia/list-services to find valid IDs.', 'ameliabooking'),
                            $missingId
                        ),
                        array('status' => 404)
                    );
                }
                $loadedNew[$missingId] = $foundArray[$missingId];
            }
        }

        $mergedList = array();
        foreach ($requestedIds as $id) {
            $mergedList[] = isset($existingById[$id]) ? $existingById[$id] : $loadedNew[$id];
        }

        return $mergedList;
    }

    /**
     * @param array<string, mixed> $user
     * @return array<string, mixed>
     */
    private static function projectUpdatedEmployee(array $user, int $fallbackId): array
    {
        $assignedIds = array();
        if (isset($user['serviceList']) && is_array($user['serviceList'])) {
            foreach ($user['serviceList'] as $svc) {
                if (is_array($svc) && !empty($svc['id'])) {
                    $assignedIds[] = (int) $svc['id'];
                }
            }
        }

        return array(
            'id'                 => isset($user['id']) ? McpDataHelper::toInt($user['id'], $fallbackId) : $fallbackId,
            'firstName'          => isset($user['firstName']) ? McpDataHelper::toString($user['firstName']) : '',
            'lastName'           => isset($user['lastName']) ? McpDataHelper::toString($user['lastName']) : '',
            'email'              => !empty($user['email']) ? McpDataHelper::toString($user['email']) : null,
            'phone'              => !empty($user['phone']) ? McpDataHelper::toString($user['phone']) : null,
            'status'             => isset($user['status']) ? McpDataHelper::toString($user['status'], 'visible') : 'visible',
            'show'               => array_key_exists('show', $user) ? McpDataHelper::toBool($user['show'], true) : true,
            'locationId'         => !empty($user['locationId']) ? McpDataHelper::toInt($user['locationId']) : null,
            'timeZone'           => !empty($user['timeZone']) ? McpDataHelper::toString($user['timeZone']) : null,
            'description'        => !empty($user['description']) ? McpDataHelper::toString($user['description']) : null,
            'assignedServiceIds' => array_values(array_unique($assignedIds)),
        );
    }
}
