<?php

/**
 * @copyright © Melograno Ventures. All rights reserved.
 * @licence   See LICENCE.md for license details.
 */

declare(strict_types=1);

namespace AmeliaBooking\Infrastructure\WP\MCP\Abilities\Service;

use AmeliaBooking\Application\Controller\Bookable\Service\UpdateServiceStatusController;
use AmeliaBooking\Infrastructure\Common\Exceptions\NotFoundException;
use AmeliaBooking\Infrastructure\WP\MCP\Abilities\AbstractAmeliaAbility;
use AmeliaBooking\Infrastructure\WP\MCP\Support\McpApplicationInvoker;
use AmeliaBooking\Infrastructure\WP\MCP\Support\McpDataHelper;
use AmeliaBooking\Infrastructure\WP\MCP\Support\McpPermissions;
use Throwable;
use WP_Error;

class UpdateServiceStatusAbility extends AbstractAmeliaAbility
{
    public function getName(): string
    {
        return 'amelia/update-service-status';
    }

    protected function getLabel(): string
    {
        return __('Update Service Status', 'ameliabooking');
    }

    protected function getDescription(): string
    {
        return __(
            'Use when the user wants to hide, pause, disable, or re-enable/show an existing service' .
            ' ("visible" or "hidden"). Confirm with the user before calling.',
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
        return array(
            'type'                 => 'object',
            'properties'           => array(
                'serviceId' => array(
                    'type'        => 'integer',
                    'minimum'     => 1,
                    'description' => 'Service ID to update (required). Use amelia/list-services to find IDs.',
                ),
                'status'    => array(
                    'type'        => 'string',
                    'enum'        => array('visible', 'hidden'),
                    'description' => 'Target service visibility status: "visible" or "hidden".',
                ),
            ),
            'required'             => array('serviceId', 'status'),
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
                'serviceId' => array('type' => 'integer'),
                'status'    => array('type' => 'string'),
                'updated'   => array('type' => 'boolean'),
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
        $status    = isset($input['status']) ? sanitize_text_field(McpDataHelper::toString($input['status'])) : '';

        if ($serviceId <= 0 || !in_array($status, array('visible', 'hidden'), true)) {
            return new WP_Error(
                'amelia_invalid_request',
                __('Valid serviceId (>0) and status ("visible" or "hidden") are required.', 'ameliabooking'),
                array('status' => 400)
            );
        }

        try {
            $existing = McpApplicationInvoker::getContainer()
                ->get('domain.bookable.service.repository')
                ->getById($serviceId);
            if ($existing === null) {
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

        $data = McpApplicationInvoker::invoke(
            UpdateServiceStatusController::class,
            array('status' => $status),
            array('id' => $serviceId)
        );

        if ($data instanceof WP_Error) {
            return $data;
        }

        return array(
            'serviceId' => $serviceId,
            'status'    => $status,
            'updated'   => true,
        );
    }

    public function checkPermission(): bool
    {
        return McpPermissions::canWriteCatalog();
    }
}
