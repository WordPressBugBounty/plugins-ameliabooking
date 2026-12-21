<?php

/**
 * @copyright © Melograno Ventures. All rights reserved.
 * @licence   See LICENCE.md for license details.
 */

declare(strict_types=1);

namespace AmeliaBooking\Infrastructure\WP\MCP\Abilities\Service;

use AmeliaBooking\Application\Controller\Bookable\Service\UpdateServiceController;
use AmeliaBooking\Domain\Collection\AbstractCollection;
use AmeliaBooking\Domain\Entity\Bookable\Service\Service;
use AmeliaBooking\Infrastructure\Common\Exceptions\NotFoundException;
use AmeliaBooking\Infrastructure\WP\MCP\Abilities\AbstractAmeliaAbility;
use AmeliaBooking\Infrastructure\WP\MCP\Support\McpApplicationInvoker;
use AmeliaBooking\Infrastructure\WP\MCP\Support\McpDataHelper;
use AmeliaBooking\Infrastructure\WP\MCP\Support\McpPermissions;
use Throwable;
use WP_Error;

class UpdateServiceAbility extends AbstractAmeliaAbility
{
    public function getName(): string
    {
        return 'amelia/update-service';
    }

    protected function getLabel(): string
    {
        return __('Update Service', 'ameliabooking');
    }

    protected function getDescription(): string
    {
        return __(
            'Use when the user wants to edit or update an existing service (price, duration, name, category,' .
            ' capacity, buffer times, assigned employees, description, or visibility on site). Only pass the fields' .
            ' that should change; omitted fields keep their existing values. ALWAYS confirm changes with the user before calling.',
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
        $properties = array(
            'serviceId'     => array(
                'type'        => 'integer',
                'minimum'     => 1,
                'description' => 'Service ID to update (required). Use amelia/list-services to find IDs.',
            ),
            'name'          => array(
                'type'        => 'string',
                'description' => 'Updated service name.',
            ),
            'categoryId'    => array(
                'type'        => 'integer',
                'minimum'     => 1,
                'description' => 'Updated category ID. Use amelia/list-categories to find IDs.',
            ),
            'duration'      => array(
                'type'        => 'integer',
                'minimum'     => 60,
                'description' => 'Updated service duration in seconds (e.g. 1800 = 30 min, 3600 = 60 min).',
            ),
            'price'         => array(
                'type'        => 'number',
                'minimum'     => 0,
                'description' => 'Updated service price.',
            ),
            'providers'     => array(
                'type'        => 'array',
                'items'       => array('type' => 'integer'),
                'description' => 'Updated list of assigned employee/provider IDs (must contain at least one ID when provided).',
            ),
            'description'   => array(
                'type'        => 'string',
                'description' => 'Updated public service description (pass "" to clear).',
            ),
            'color'         => array(
                'type'        => 'string',
                'description' => 'Updated hex color (e.g. "#1788FB").',
            ),
            'applyGlobally' => array(
                'type'        => 'boolean',
                'description' => 'Apply price/capacity changes across all assigned employees. Default: false.',
            ),
        );

        // Always declared so a group-capacity request on a lower plan reaches execute() and gets
        // the plan message, instead of a schema error about an unknown property.
        $properties['minCapacity'] = array(
            'type'        => 'integer',
            'minimum'     => 1,
            'description' => McpPermissions::isStarterAvailable()
                ? 'Updated minimum capacity per appointment.'
                : 'Updated minimum capacity per appointment. Only 1 is available on the current Amelia plan; group services need a higher plan.',
        );
        $properties['maxCapacity'] = array(
            'type'        => 'integer',
            'minimum'     => 1,
            'description' => McpPermissions::isStarterAvailable()
                ? 'Updated maximum capacity per appointment.'
                : 'Updated maximum capacity per appointment. Only 1 is available on the current Amelia plan; group services need a higher plan.',
        );

        if (McpPermissions::isStarterAvailable()) {
            $properties['timeBefore'] = array(
                'type'        => 'integer',
                'minimum'     => 0,
                'description' => 'Buffer time before the appointment in seconds (0 to clear).',
            );
            $properties['timeAfter']  = array(
                'type'        => 'integer',
                'minimum'     => 0,
                'description' => 'Buffer time after the appointment in seconds (0 to clear).',
            );
            $properties['show']       = array(
                'type'        => 'boolean',
                'description' => 'Whether to display the service on frontend booking forms.',
            );
        }

        if (McpPermissions::isDepositAvailable()) {
            $properties['depositPayment'] = array(
                'type'        => 'string',
                'enum'        => array('disabled', 'fixed', 'percentage'),
                'description' => 'Updated deposit payment mode ("disabled", "fixed", or "percentage").',
            );
            $properties['deposit']        = array(
                'type'        => 'number',
                'minimum'     => 0,
                'description' => 'Updated deposit amount.',
            );
        }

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
        return array(
            'type'       => 'object',
            'properties' => array(
                'service'       => array(
                    'type'       => 'object',
                    'properties' => array(
                        'id'          => array('type' => 'integer'),
                        'name'        => array('type' => 'string'),
                        'categoryId'  => array('type' => 'integer'),
                        'duration'    => array('type' => 'integer'),
                        'price'       => array('type' => 'number'),
                        'minCapacity' => array('type' => 'integer'),
                        'maxCapacity' => array('type' => 'integer'),
                        'status'      => array('type' => 'string'),
                        'show'        => array('type' => 'boolean'),
                        'color'       => array('type' => 'string'),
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
        $serviceId = isset($input['serviceId']) ? McpDataHelper::toInt($input['serviceId']) : 0;
        if ($serviceId <= 0) {
            return new WP_Error(
                'amelia_invalid_service',
                __('Valid serviceId (>0) is required.', 'ameliabooking'),
                array('status' => 400)
            );
        }

        if (array_key_exists('providers', $input)) {
            try {
                $unknownProviders = AddServiceAbility::findUnknownProviderIds(
                    McpDataHelper::toPositiveIntList($input['providers'])
                );
            } catch (Throwable $e) {
                return McpApplicationInvoker::commandFailed($e);
            }
            if ($unknownProviders !== array()) {
                return new WP_Error(
                    'amelia_invalid_service',
                    sprintf(
                        /* translators: %s: comma-separated IDs */
                        __('These provider IDs are not employees: %s. Use amelia/list-employees to find valid IDs.', 'ameliabooking'),
                        implode(', ', $unknownProviders)
                    ),
                    array('status' => 400)
                );
            }
        }

        if (
            (array_key_exists('depositPayment', $input) || array_key_exists('deposit', $input))
            && !McpPermissions::isDepositAvailable()
        ) {
            return new WP_Error(
                'amelia_feature_unavailable',
                __('Deposit payments are not available or enabled in your current Amelia setup.', 'ameliabooking'),
                array('status' => 403)
            );
        }

        if (!McpPermissions::isStarterAvailable()) {
            $reqMin = isset($input['minCapacity']) ? McpDataHelper::toInt($input['minCapacity'], 1) : 1;
            $reqMax = isset($input['maxCapacity']) ? McpDataHelper::toInt($input['maxCapacity'], 1) : 1;
            if (
                $reqMin > 1
                || $reqMax > 1
                || array_key_exists('timeBefore', $input)
                || array_key_exists('timeAfter', $input)
                || array_key_exists('show', $input)
            ) {
                return new WP_Error(
                    'amelia_feature_unavailable',
                    __('Group service capacity, buffer times, and frontend visibility toggles are not available in your current Amelia plan.', 'ameliabooking'),
                    array('status' => 403)
                );
            }
        }

        $container = McpApplicationInvoker::getContainer();

        try {
            $collection = $container->get('domain.bookable.service.repository')
                ->getByCriteria(array('services' => array($serviceId)));
            $existing   = $collection instanceof AbstractCollection && $collection->keyExists($serviceId)
                ? $collection->getItem($serviceId)
                : null;
            if (!$existing instanceof Service) {
                throw new NotFoundException('Service not found');
            }
        } catch (Throwable $e) {
            return new WP_Error(
                'amelia_not_found',
                sprintf(
                    /* translators: %d: service ID */
                    __('Service ID %d not found. Use amelia/list-services to find valid IDs.', 'ameliabooking'),
                    $serviceId
                ),
                array('status' => 404)
            );
        }

        $existingProvidersMap = $container->get('domain.users.providers.repository')
            ->getProvidersServices(array($serviceId));
        $existingProviderIds  = is_array($existingProvidersMap)
            ? array_map('intval', array_keys($existingProvidersMap))
            : array();

        $merged = self::mergeServiceUpdatePayload($existing->toArray(), $existingProviderIds, $input);
        if ($merged instanceof WP_Error) {
            return $merged;
        }

        $data = McpApplicationInvoker::invoke(
            UpdateServiceController::class,
            $merged['payload'],
            array('id' => $serviceId)
        );

        if ($data instanceof WP_Error) {
            return $data;
        }

        $data           = is_array($data) ? $data : array();
        $updatedService = isset($data['service']) && is_array($data['service'])
            ? $data['service']
            : $merged['payload'];

        return array(
            'service'       => array(
                'id'          => isset($updatedService['id']) ? McpDataHelper::toInt($updatedService['id'], $serviceId) : $serviceId,
                'name'        => isset($updatedService['name']) ? McpDataHelper::toString($updatedService['name']) : '',
                'categoryId'  => isset($updatedService['categoryId']) ? McpDataHelper::toInt($updatedService['categoryId']) : 0,
                'duration'    => isset($updatedService['duration']) ? McpDataHelper::toInt($updatedService['duration']) : 0,
                'price'       => isset($updatedService['price']) ? McpDataHelper::toFloat($updatedService['price']) : 0.0,
                'minCapacity' => isset($updatedService['minCapacity']) ? McpDataHelper::toInt($updatedService['minCapacity'], 1) : 1,
                'maxCapacity' => isset($updatedService['maxCapacity']) ? McpDataHelper::toInt($updatedService['maxCapacity'], 1) : 1,
                'status'      => isset($updatedService['status']) ? McpDataHelper::toString($updatedService['status'], 'visible') : 'visible',
                'show'        => isset($updatedService['show']) ? McpDataHelper::toBool($updatedService['show'], true) : true,
                'color'       => isset($updatedService['color']) ? McpDataHelper::toString($updatedService['color'], '#1788FB') : '#1788FB',
            ),
            'updatedFields' => $merged['updatedFields'],
        );
    }

    public function checkPermission(): bool
    {
        return McpPermissions::canWriteCatalog();
    }

    /**
     * Merge partial MCP update fields onto an existing Service::toArray() snapshot.
     *
     * @param array<string, mixed> $existing
     * @param array<int, int>      $existingProviderIds
     * @param array<string, mixed> $input
     * @return array{payload: array<string, mixed>, updatedFields: array<int, string>}|WP_Error
     */
    public static function mergeServiceUpdatePayload(
        array $existing,
        array $existingProviderIds,
        array $input
    ) {
        if (!McpPermissions::isStarterAvailable()) {
            $reqMin = isset($input['minCapacity']) ? McpDataHelper::toInt($input['minCapacity'], 1) : 1;
            $reqMax = isset($input['maxCapacity']) ? McpDataHelper::toInt($input['maxCapacity'], 1) : 1;
            if (
                $reqMin > 1
                || $reqMax > 1
                || array_key_exists('timeBefore', $input)
                || array_key_exists('timeAfter', $input)
                || array_key_exists('show', $input)
            ) {
                return new WP_Error(
                    'amelia_feature_unavailable',
                    __('Group service capacity, buffer times, and frontend visibility toggles are not available in your current Amelia plan.', 'ameliabooking'),
                    array('status' => 403)
                );
            }
        }

        if (
            (array_key_exists('depositPayment', $input) || array_key_exists('deposit', $input))
            && !McpPermissions::isDepositAvailable()
        ) {
            return new WP_Error(
                'amelia_feature_unavailable',
                __('Deposit payments are not available or enabled in your current Amelia setup.', 'ameliabooking'),
                array('status' => 403)
            );
        }

        $payload               = $existing;
        $payload['providers']  = $existingProviderIds;
        $updatedFields         = array();

        if (array_key_exists('name', $input)) {
            $name = sanitize_text_field(trim(McpDataHelper::toString($input['name'])));
            if ($name === '') {
                return new WP_Error(
                    'amelia_invalid_service',
                    __('Service name cannot be empty.', 'ameliabooking'),
                    array('status' => 400)
                );
            }
            $payload['name'] = $name;
            $updatedFields[] = 'name';
        }

        if (array_key_exists('categoryId', $input)) {
            $categoryId = McpDataHelper::toInt($input['categoryId']);
            if ($categoryId <= 0) {
                return new WP_Error(
                    'amelia_invalid_service',
                    __('categoryId must be a positive integer.', 'ameliabooking'),
                    array('status' => 400)
                );
            }
            $payload['categoryId'] = $categoryId;
            $updatedFields[]       = 'categoryId';
        }

        if (array_key_exists('duration', $input)) {
            $duration = McpDataHelper::toInt($input['duration']);
            if ($duration <= 0) {
                return new WP_Error(
                    'amelia_invalid_service',
                    __('duration must be a positive integer in seconds.', 'ameliabooking'),
                    array('status' => 400)
                );
            }
            $payload['duration'] = $duration;
            $updatedFields[]     = 'duration';
        }

        if (array_key_exists('price', $input)) {
            if (!is_numeric($input['price']) || (float) $input['price'] < 0.0) {
                return new WP_Error(
                    'amelia_invalid_service',
                    __('price must be a non-negative number.', 'ameliabooking'),
                    array('status' => 400)
                );
            }
            $payload['price'] = (float) $input['price'];
            $updatedFields[]  = 'price';
        }

        if (array_key_exists('minCapacity', $input)) {
            $minCap = McpDataHelper::toInt($input['minCapacity']);
            if ($minCap < 1) {
                return new WP_Error(
                    'amelia_invalid_service',
                    __('minCapacity must be at least 1.', 'ameliabooking'),
                    array('status' => 400)
                );
            }
            $payload['minCapacity'] = $minCap;
            $updatedFields[]        = 'minCapacity';
        }

        if (array_key_exists('maxCapacity', $input)) {
            $maxCap = McpDataHelper::toInt($input['maxCapacity']);
            if ($maxCap < 1) {
                return new WP_Error(
                    'amelia_invalid_service',
                    __('maxCapacity must be at least 1.', 'ameliabooking'),
                    array('status' => 400)
                );
            }
            $payload['maxCapacity'] = $maxCap;
            $updatedFields[]        = 'maxCapacity';
        }

        $finalMin = isset($payload['minCapacity']) ? McpDataHelper::toInt($payload['minCapacity'], 1) : 1;
        $finalMax = isset($payload['maxCapacity']) ? McpDataHelper::toInt($payload['maxCapacity'], 1) : 1;
        if ($finalMin > $finalMax) {
            return new WP_Error(
                'amelia_invalid_service',
                __('minCapacity cannot exceed maxCapacity.', 'ameliabooking'),
                array('status' => 400)
            );
        }

        if (array_key_exists('timeBefore', $input)) {
            $tb = McpDataHelper::toInt($input['timeBefore'], -1);
            if ($tb < 0) {
                return new WP_Error(
                    'amelia_invalid_service',
                    __('timeBefore must be >= 0 seconds.', 'ameliabooking'),
                    array('status' => 400)
                );
            }
            $payload['timeBefore'] = $tb > 0 ? $tb : null;
            $updatedFields[]       = 'timeBefore';
        }

        if (array_key_exists('timeAfter', $input)) {
            $ta = McpDataHelper::toInt($input['timeAfter'], -1);
            if ($ta < 0) {
                return new WP_Error(
                    'amelia_invalid_service',
                    __('timeAfter must be >= 0 seconds.', 'ameliabooking'),
                    array('status' => 400)
                );
            }
            $payload['timeAfter'] = $ta > 0 ? $ta : null;
            $updatedFields[]      = 'timeAfter';
        }

        if (array_key_exists('providers', $input)) {
            $providerIds = McpDataHelper::toPositiveIntList($input['providers']);
            if ($providerIds === array()) {
                return new WP_Error(
                    'amelia_invalid_service',
                    __('providers must contain at least one positive employee ID.', 'ameliabooking'),
                    array('status' => 400)
                );
            }
            $payload['providers'] = $providerIds;
            $updatedFields[]      = 'providers';
        }

        if (array_key_exists('description', $input)) {
            $payload['description'] = sanitize_textarea_field(McpDataHelper::toString($input['description']));
            $updatedFields[]        = 'description';
        }

        if (array_key_exists('color', $input)) {
            $color = sanitize_text_field(trim(McpDataHelper::toString($input['color'])));
            if ($color !== '') {
                $payload['color'] = $color;
                $updatedFields[]  = 'color';
            }
        }

        if (array_key_exists('show', $input)) {
            $payload['show'] = McpDataHelper::toBool($input['show'], true);
            $updatedFields[] = 'show';
        }

        if (array_key_exists('depositPayment', $input)) {
            $dp = McpDataHelper::toString($input['depositPayment']);
            if (!in_array($dp, array('disabled', 'fixed', 'percentage'), true)) {
                return new WP_Error(
                    'amelia_invalid_service',
                    __('depositPayment must be "disabled", "fixed", or "percentage".', 'ameliabooking'),
                    array('status' => 400)
                );
            }
            $payload['depositPayment'] = $dp;
            $updatedFields[]           = 'depositPayment';
        }

        if (array_key_exists('deposit', $input)) {
            if (!is_numeric($input['deposit']) || (float) $input['deposit'] < 0.0) {
                return new WP_Error(
                    'amelia_invalid_service',
                    __('deposit must be a non-negative number.', 'ameliabooking'),
                    array('status' => 400)
                );
            }
            $payload['deposit'] = (float) $input['deposit'];
            $updatedFields[]    = 'deposit';
        }

        if ($updatedFields === array()) {
            return new WP_Error(
                'amelia_invalid_service',
                __('Provide at least one field to update on the service.', 'ameliabooking'),
                array('status' => 400)
            );
        }

        $payload['applyGlobally'] = array_key_exists('applyGlobally', $input)
            ? McpDataHelper::toBool($input['applyGlobally'], false)
            : false;

        return array(
            'payload'       => $payload,
            'updatedFields' => $updatedFields,
        );
    }
}
