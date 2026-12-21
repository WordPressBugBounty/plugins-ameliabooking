<?php

/**
 * @copyright © Melograno Ventures. All rights reserved.
 * @licence   See LICENCE.md for license details.
 */

declare(strict_types=1);

namespace AmeliaBooking\Infrastructure\WP\MCP\Abilities\Employee;

use AmeliaBooking\Application\Controller\User\Provider\GetProvidersController;
use AmeliaBooking\Infrastructure\WP\MCP\Abilities\AbstractAmeliaAbility;
use AmeliaBooking\Infrastructure\WP\MCP\Support\McpApplicationInvoker;
use AmeliaBooking\Infrastructure\WP\MCP\Support\McpDataHelper;
use AmeliaBooking\Infrastructure\WP\MCP\Support\McpPermissions;
use WP_Error;

class ListEmployeesAbility extends AbstractAmeliaAbility
{
    public function getName(): string
    {
        return 'amelia/list-employees';
    }

    protected function getLabel(): string
    {
        return __('List Employees', 'ameliabooking');
    }

    protected function getDescription(): string
    {
        return __(
            'Use when the user asks about staff, employees, therapists, or who performs a service.' .
            ' Returns provider IDs required by amelia/create-appointment and amelia/check-availability.' .
            ' Results are paginated (use page and limit; default 25 per page).',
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
    protected function getInputSchema(): array
    {
        return array(
            'type'                 => 'object',
            'default'              => array(),
            'properties'           => array(
                'limit'  => array(
                    'type'        => 'integer',
                    'minimum'     => 1,
                    'maximum'     => 500,
                    'description' => 'Number of employees per page (default 25, max 500). Use with page for pagination.',
                ),
                'page'   => array(
                    'type'        => 'integer',
                    'minimum'     => 1,
                    'description' => 'Page number for pagination (default 1)',
                ),
                'search' => array(
                    'type'        => 'string',
                    'description' => 'Search employees by name',
                ),
            ),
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
                'users'         => array(
                    'type'  => 'array',
                    'items' => array(
                        'type'       => 'object',
                        'properties' => array(
                            'id'              => array('type' => 'integer', 'description' => 'Provider/employee ID'),
                            'firstName'       => array('type' => 'string'),
                            'lastName'        => array('type' => 'string'),
                            'email'           => array('type' => array('string', 'null')),
                            'phone'           => array('type' => array('string', 'null')),
                            'type'            => array('type' => 'string', 'description' => 'Always "provider"'),
                            'status'          => array('type' => 'string', 'description' => '"visible" or "hidden"'),
                            'locationId'      => array('type' => array('integer', 'null')),
                            'timeZone'        => array('type' => array('string', 'null')),
                            'serviceList'     => array(
                                'type'        => 'array',
                                'items'       => array('type' => 'object'),
                                'description' => 'Services this provider delivers',
                            ),
                            'pictureFullPath' => array('type' => array('string', 'null')),
                        ),
                    ),
                ),
                'countFiltered' => array('type' => 'integer'),
                'countTotal'    => array('type' => 'integer'),
            ),
        );
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>|WP_Error
     */
    public function execute(array $input)
    {
        $params = McpDataHelper::getListPaginationParams($input);

        if (!empty($input['search'])) {
            $params['search'] = sanitize_text_field((string) $input['search']);
        }

        $data = McpApplicationInvoker::invoke(GetProvidersController::class, $params, array(), 'GET');
        if ($data instanceof WP_Error) {
            return $data;
        }

        $data  = is_array($data) ? $data : array();
        $users = self::projectEmployees(isset($data['users']) ? $data['users'] : array());

        return array(
            'users'         => $users,
            'countFiltered' => isset($data['countFiltered']) ? (int) $data['countFiltered'] : count($users),
            'countTotal'    => isset($data['countTotal']) ? (int) $data['countTotal'] : count($users),
        );
    }

    public function checkPermission(): bool
    {
        return McpPermissions::canReadEmployees();
    }

    /**
     * @param mixed $users
     * @return array<int, array<string, mixed>>
     */
    public static function projectEmployees($users): array
    {
        return McpDataHelper::mapList($users, function ($user) {
            return array(
                'id'              => isset($user['id']) ? (int) $user['id'] : 0,
                'firstName'       => isset($user['firstName']) ? (string) $user['firstName'] : '',
                'lastName'        => isset($user['lastName']) ? (string) $user['lastName'] : '',
                'email'           => !empty($user['email']) ? (string) $user['email'] : null,
                'phone'           => !empty($user['phone']) ? (string) $user['phone'] : null,
                'type'            => isset($user['type']) ? (string) $user['type'] : 'provider',
                'status'          => isset($user['status']) ? (string) $user['status'] : '',
                'locationId'      => !empty($user['locationId']) ? (int) $user['locationId'] : null,
                'timeZone'        => !empty($user['timeZone']) ? (string) $user['timeZone'] : null,
                'serviceList'     => McpDataHelper::mapList(
                    isset($user['serviceList']) ? $user['serviceList'] : array(),
                    function ($service) {
                        return array(
                            'id'          => isset($service['id']) ? McpDataHelper::toInt($service['id']) : 0,
                            'name'        => isset($service['name']) ? McpDataHelper::toString($service['name']) : '',
                            'price'       => isset($service['price']) ? McpDataHelper::toFloat($service['price']) : 0.0,
                            'duration'    => isset($service['duration']) ? McpDataHelper::toInt($service['duration']) : 0,
                            'minCapacity' => isset($service['minCapacity']) ? McpDataHelper::toInt($service['minCapacity'], 1) : 1,
                            'maxCapacity' => isset($service['maxCapacity']) ? McpDataHelper::toInt($service['maxCapacity'], 1) : 1,
                            'categoryId'  => isset($service['categoryId']) ? McpDataHelper::toInt($service['categoryId']) : 0,
                            'status'      => isset($service['status']) ? McpDataHelper::toString($service['status']) : '',
                        );
                    }
                ),
                'pictureFullPath' => !empty($user['pictureFullPath']) ? (string) $user['pictureFullPath'] : null,
            );
        });
    }
}
