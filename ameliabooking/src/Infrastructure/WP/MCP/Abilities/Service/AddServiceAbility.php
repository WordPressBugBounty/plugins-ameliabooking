<?php

/**
 * @copyright © Melograno Ventures. All rights reserved.
 * @licence   See LICENCE.md for license details.
 */

declare(strict_types=1);

namespace AmeliaBooking\Infrastructure\WP\MCP\Abilities\Service;

use AmeliaBooking\Application\Controller\Bookable\Service\AddServiceController;
use AmeliaBooking\Infrastructure\Common\Exceptions\NotFoundException;
use AmeliaBooking\Infrastructure\WP\MCP\Abilities\AbstractAmeliaAbility;
use AmeliaBooking\Infrastructure\WP\MCP\Support\McpApplicationInvoker;
use AmeliaBooking\Infrastructure\WP\MCP\Support\McpDataHelper;
use AmeliaBooking\Infrastructure\WP\MCP\Support\McpPermissions;
use Throwable;
use WP_Error;

class AddServiceAbility extends AbstractAmeliaAbility
{
    public function getName(): string
    {
        return 'amelia/add-service';
    }

    protected function getLabel(): string
    {
        return __('Add Service', 'ameliabooking');
    }

    protected function getDescription(): string
    {
        return __(
            'Use when the user wants to add, create, or set up a new bookable service.' .
            ' Use amelia/list-categories (or amelia/add-category) first to obtain categoryId.' .
            ' ALWAYS confirm the service name, category, duration, price, and assigned employees with the user before calling.',
            'ameliabooking'
        );
    }

    protected function getCategory(): string
    {
        return self::CATEGORY_WRITE;
    }

    /**
     * @return array<string, mixed>
     */
    protected function getInputSchema(): array
    {
        $properties = array(
            'name'       => array(
                'type'        => 'string',
                'description' => 'Service name (required). Ask the user to confirm this value before calling the ability.',
            ),
            'categoryId' => array(
                'type'        => 'integer',
                'description' => 'Category ID (required). Use amelia/list-categories to find IDs or amelia/add-category to create one.',
            ),
            'duration'   => array(
                'type'        => 'integer',
                'minimum'     => 1,
                'description' => 'Duration in seconds (required). Example: 3600 for 1 hour',
            ),
            'price'      => array(
                'type'        => 'number',
                'minimum'     => 0,
                'description' => 'Service price (required)',
            ),
            'providers'  => array(
                'type'        => 'array',
                'items'       => array('type' => 'integer'),
                'description' => 'Array of provider IDs (required). Use amelia/list-employees to find IDs or amelia/add-employee to create one.',
            ),
        );

        // Always declared so a group-capacity request on a lower plan reaches execute() and gets
        // the plan message, instead of a schema error about an unknown property.
        $properties['minCapacity'] = array(
            'type'        => 'integer',
            'minimum'     => 1,
            'description' => McpPermissions::isStarterAvailable()
                ? 'Minimum capacity per appointment. Default: 1'
                : 'Minimum capacity per appointment. Only 1 is available on the current Amelia plan; group services need a higher plan.',
        );
        $properties['maxCapacity'] = array(
            'type'        => 'integer',
            'minimum'     => 1,
            'description' => McpPermissions::isStarterAvailable()
                ? 'Maximum capacity per appointment. Default: 1'
                : 'Maximum capacity per appointment. Only 1 is available on the current Amelia plan; group services need a higher plan.',
        );

        if (McpPermissions::isStarterAvailable()) {
            $properties['show'] = array(
                'type'        => 'boolean',
                'description' => 'Whether to show the service on the website. Default: true',
            );
        }

        $properties['color'] = array(
            'type'        => 'string',
            'description' => 'Service color as a hex value (e.g. "#1788FB"). Default: #1788FB',
        );

        return array(
            'type'                 => 'object',
            'properties'           => $properties,
            'required'             => array('name', 'categoryId', 'duration', 'price', 'providers'),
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
                'service' => array(
                    'type'        => 'object',
                    'description' => 'The newly created service',
                    'properties'  => array(
                        'id'          => array('type' => 'integer', 'description' => 'Assigned service ID'),
                        'name'        => array('type' => 'string'),
                        'color'       => array('type' => 'string'),
                        'price'       => array('type' => 'number'),
                        'duration'    => array('type' => 'integer', 'description' => 'Duration in seconds'),
                        'minCapacity' => array('type' => 'integer'),
                        'maxCapacity' => array('type' => 'integer'),
                        'categoryId'  => array('type' => 'integer'),
                        'status'      => array('type' => 'string'),
                        'show'        => array('type' => 'boolean'),
                    ),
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
        $name       = isset($input['name']) ? sanitize_text_field(McpDataHelper::toString($input['name'])) : '';
        $categoryId = isset($input['categoryId']) ? McpDataHelper::toInt($input['categoryId']) : 0;
        $duration   = isset($input['duration']) ? McpDataHelper::toInt($input['duration']) : 0;
        $price      = isset($input['price']) && is_numeric($input['price']) ? McpDataHelper::toFloat($input['price']) : -1.0;
        $providers  = isset($input['providers']) ? McpDataHelper::toPositiveIntList($input['providers']) : array();

        if ($name === '' || $categoryId <= 0 || $duration <= 0 || $price < 0.0 || $providers === array()) {
            return new WP_Error(
                'amelia_invalid_service',
                __('Valid name, categoryId (>0), duration (>0), price (>=0), and non-empty providers[] are required.', 'ameliabooking'),
                array('status' => 400)
            );
        }

        if (!McpPermissions::isStarterAvailable()) {
            $reqMin  = isset($input['minCapacity']) ? McpDataHelper::toInt($input['minCapacity'], 1) : 1;
            $reqMax  = isset($input['maxCapacity']) ? McpDataHelper::toInt($input['maxCapacity'], 1) : 1;
            $reqShow = array_key_exists('show', $input) ? McpDataHelper::toBool($input['show'], true) : true;
            if ($reqMin > 1 || $reqMax > 1 || !$reqShow) {
                return new WP_Error(
                    'amelia_feature_unavailable',
                    __('Group service capacity and frontend visibility toggles are not available in your current Amelia plan.', 'ameliabooking'),
                    array('status' => 403)
                );
            }
        }

        $color = isset($input['color']) ? sanitize_text_field(McpDataHelper::toString($input['color'])) : '';
        if ($color === '') {
            $color = '#1788FB';
        }
        $show = isset($input['show']) ? McpDataHelper::toBool($input['show'], true) : true;

        $minCapacity = isset($input['minCapacity']) ? max(1, McpDataHelper::toInt($input['minCapacity'], 1)) : 1;
        $maxCapacity = isset($input['maxCapacity']) ? max(1, McpDataHelper::toInt($input['maxCapacity'], 1)) : 1;
        if ($minCapacity > $maxCapacity) {
            return new WP_Error(
                'amelia_invalid_service',
                __('minCapacity cannot exceed maxCapacity.', 'ameliabooking'),
                array('status' => 400)
            );
        }

        try {
            $unknownProviders = self::findUnknownProviderIds($providers);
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

        $data = McpApplicationInvoker::invoke(
            AddServiceController::class,
            array(
                'name'             => $name,
                'categoryId'       => $categoryId,
                'duration'         => $duration,
                'price'            => $price,
                'minCapacity'      => $minCapacity,
                'maxCapacity'      => $maxCapacity,
                'providers'        => $providers,
                'color'            => $color,
                'status'           => 'visible',
                'show'             => $show,
                'description'      => '',
                'depositPayment'   => 'disabled',
                'recurringCycle'   => 'disabled',
                'recurringSub'     => 'future',
                'recurringPayment' => 0,
                'deposit'          => 0,
            )
        );

        if ($data instanceof WP_Error) {
            return $data;
        }

        $data    = is_array($data) ? $data : array();
        $service = isset($data['service']) && is_array($data['service']) ? $data['service'] : array();

        return array(
            'service' => self::projectCreatedService($service, $name, $color, $price, $duration, $categoryId, $show),
        );
    }

    /**
     * @param array<int, int> $providerIds
     * @return array<int, int> IDs that do not belong to an Amelia employee
     */
    public static function findUnknownProviderIds(array $providerIds): array
    {
        $repository = McpApplicationInvoker::getContainer()->get('domain.users.providers.repository');
        $unknown    = array();

        foreach ($providerIds as $providerId) {
            try {
                $provider = $repository->getById($providerId);
            } catch (NotFoundException $e) {
                $provider = null;
            }

            if ($provider === null) {
                $unknown[] = $providerId;
            }
        }

        return $unknown;
    }

    public function checkPermission(): bool
    {
        return McpPermissions::canWriteCatalog();
    }

    /**
     * @param array<string, mixed> $service
     * @return array<string, mixed>
     */
    public static function projectCreatedService(
        array $service,
        string $fallbackName = '',
        string $fallbackColor = '#1788FB',
        float $fallbackPrice = 0.0,
        int $fallbackDuration = 0,
        int $fallbackCategoryId = 0,
        bool $fallbackShow = true
    ): array {
        return array(
            'id'          => isset($service['id']) ? McpDataHelper::toInt($service['id']) : 0,
            'name'        => isset($service['name']) ? McpDataHelper::toString($service['name'], $fallbackName) : $fallbackName,
            'color'       => isset($service['color']) ? McpDataHelper::toString($service['color'], $fallbackColor) : $fallbackColor,
            'price'       => isset($service['price']) ? McpDataHelper::toFloat($service['price'], $fallbackPrice) : $fallbackPrice,
            'duration'    => isset($service['duration']) ? McpDataHelper::toInt($service['duration'], $fallbackDuration) : $fallbackDuration,
            'minCapacity' => isset($service['minCapacity']) ? McpDataHelper::toInt($service['minCapacity'], 1) : 1,
            'maxCapacity' => isset($service['maxCapacity']) ? McpDataHelper::toInt($service['maxCapacity'], 1) : 1,
            'categoryId'  => isset($service['categoryId']) ? McpDataHelper::toInt($service['categoryId'], $fallbackCategoryId) : $fallbackCategoryId,
            'status'      => isset($service['status']) ? McpDataHelper::toString($service['status'], 'visible') : 'visible',
            'show'        => array_key_exists('show', $service) ? McpDataHelper::toBool($service['show'], $fallbackShow) : $fallbackShow,
        );
    }
}
