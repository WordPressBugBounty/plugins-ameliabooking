<?php

/**
 * @copyright © Melograno Ventures. All rights reserved.
 * @licence   See LICENCE.md for license details.
 */

declare(strict_types=1);

namespace AmeliaBooking\Infrastructure\WP\MCP\Abilities\Employee;

use AmeliaBooking\Application\Controller\User\Provider\UpdateProviderStatusController;
use AmeliaBooking\Domain\Entity\User\Provider;
use AmeliaBooking\Infrastructure\Common\Exceptions\NotFoundException;
use AmeliaBooking\Infrastructure\WP\MCP\Abilities\AbstractAmeliaAbility;
use AmeliaBooking\Infrastructure\WP\MCP\Support\McpApplicationInvoker;
use AmeliaBooking\Infrastructure\WP\MCP\Support\McpDataHelper;
use AmeliaBooking\Infrastructure\WP\MCP\Support\McpPermissions;
use WP_Error;

class UpdateEmployeeStatusAbility extends AbstractAmeliaAbility
{
    public function getName(): string
    {
        return 'amelia/update-employee-status';
    }

    protected function getLabel(): string
    {
        return __('Update Employee Status', 'ameliabooking');
    }

    protected function getDescription(): string
    {
        return __(
            'Use when the user wants to hide (temporarily deactivate) or make visible (activate) an employee.' .
            ' Use amelia/list-employees first to find employeeId, and confirm the change with the user before calling.',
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
                'employeeId' => array(
                    'type'        => 'integer',
                    'minimum'     => 1,
                    'description' => 'Employee/provider ID (required). Use amelia/list-employees to find IDs.',
                ),
                'status'     => array(
                    'type'        => 'string',
                    'enum'        => array('visible', 'hidden'),
                    'description' => '"visible" to activate the employee, or "hidden" to hide them from booking.',
                ),
            ),
            'required'             => array('employeeId', 'status'),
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
                'employeeId' => array('type' => 'integer'),
                'status'     => array('type' => 'string'),
                'updated'    => array('type' => 'boolean'),
            ),
        );
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>|WP_Error
     */
    public function execute(array $input)
    {
        $employeeId = isset($input['employeeId']) ? McpDataHelper::toInt($input['employeeId']) : 0;
        $status     = isset($input['status']) ? sanitize_text_field(McpDataHelper::toString($input['status'])) : '';

        if ($employeeId <= 0 || !in_array($status, array('visible', 'hidden'), true)) {
            return new WP_Error(
                'amelia_invalid_request',
                __('Valid employeeId (>0) and status ("visible" or "hidden") are required.', 'ameliabooking'),
                array('status' => 400)
            );
        }

        try {
            $provider = McpApplicationInvoker::getContainer()
                ->get('domain.users.providers.repository')
                ->getById($employeeId);
            if (!$provider instanceof Provider) {
                throw new NotFoundException('Employee not found');
            }
        } catch (NotFoundException $e) {
            return new WP_Error(
                'amelia_not_found',
                sprintf(
                    /* translators: %d: employee ID */
                    __('Employee ID %d not found. Use amelia/list-employees to find valid IDs.', 'ameliabooking'),
                    $employeeId
                ),
                array('status' => 404)
            );
        }

        $result = McpApplicationInvoker::invoke(
            UpdateProviderStatusController::class,
            array('status' => $status),
            array('id' => $employeeId)
        );

        if ($result instanceof WP_Error) {
            return $result;
        }

        return array(
            'employeeId' => $employeeId,
            'status'     => $status,
            'updated'    => true,
        );
    }

    public function checkPermission(): bool
    {
        return McpPermissions::canWriteEmployees();
    }
}
