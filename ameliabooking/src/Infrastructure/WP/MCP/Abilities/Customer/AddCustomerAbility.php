<?php

/**
 * @copyright © Melograno Ventures. All rights reserved.
 * @licence   See LICENCE.md for license details.
 */

declare(strict_types=1);

namespace AmeliaBooking\Infrastructure\WP\MCP\Abilities\Customer;

use AmeliaBooking\Application\Controller\User\Customer\AddCustomerController;
use AmeliaBooking\Infrastructure\WP\MCP\Abilities\AbstractAmeliaAbility;
use AmeliaBooking\Infrastructure\WP\MCP\Support\McpApplicationInvoker;
use AmeliaBooking\Infrastructure\WP\MCP\Support\McpDataHelper;
use AmeliaBooking\Infrastructure\WP\MCP\Support\McpPermissions;
use WP_Error;

class AddCustomerAbility extends AbstractAmeliaAbility
{
    public function getName(): string
    {
        return 'amelia/add-customer';
    }

    protected function getLabel(): string
    {
        return __('Add Customer', 'ameliabooking');
    }

    protected function getDescription(): string
    {
        return __(
            'Use when the user wants to register, add, or create a new customer/client.' .
            ' ALWAYS confirm first name, last name, and email with the user before calling this ability.',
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
        return array(
            'type'                 => 'object',
            'properties'           => array(
                'firstName' => array(
                    'type'        => 'string',
                    'description' => 'Customer first name (required). Confirm with the user before submitting.',
                ),
                'lastName'  => array(
                    'type'        => 'string',
                    'description' => 'Customer last name (required). Confirm with the user before submitting.',
                ),
                'email'     => array(
                    'type'        => 'string',
                    'format'      => 'email',
                    'description' => 'Customer email address (required). Confirm with the user before submitting.',
                ),
                'phone'     => array('type' => 'string', 'description' => 'Customer phone number (optional)'),
            ),
            'required'             => array('firstName', 'lastName', 'email'),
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
                'user' => array(
                    'type'        => 'object',
                    'description' => 'The newly created customer',
                    'properties'  => array(
                        'id'        => array('type' => 'integer', 'description' => 'Assigned customer ID'),
                        'firstName' => array('type' => 'string'),
                        'lastName'  => array('type' => 'string'),
                        'email'     => array('type' => array('string', 'null')),
                        'phone'     => array('type' => array('string', 'null')),
                        'type'      => array('type' => 'string', 'description' => 'Always "customer"'),
                        'status'    => array('type' => 'string'),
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
        $firstName = isset($input['firstName']) ? sanitize_text_field(McpDataHelper::toString($input['firstName'])) : '';
        $lastName  = isset($input['lastName']) ? sanitize_text_field(McpDataHelper::toString($input['lastName'])) : '';
        $email     = isset($input['email']) ? sanitize_email(McpDataHelper::toString($input['email'])) : '';

        if ($firstName === '' || $lastName === '' || $email === '' || !is_email($email)) {
            return new WP_Error(
                'amelia_invalid_customer',
                __('Valid firstName, lastName, and email address are required.', 'ameliabooking'),
                array('status' => 400)
            );
        }

        $body = array(
            'firstName' => $firstName,
            'lastName'  => $lastName,
            'email'     => $email,
            'type'      => 'customer',
            'status'    => 'visible',
        );

        $phone = isset($input['phone']) ? sanitize_text_field(McpDataHelper::toString($input['phone'])) : '';
        if ($phone !== '') {
            $body['phone'] = $phone;
        }

        $data = McpApplicationInvoker::invoke(AddCustomerController::class, $body);
        if ($data instanceof WP_Error) {
            return $data;
        }

        $data = is_array($data) ? $data : array();
        $user = isset($data['user']) && is_array($data['user']) ? $data['user'] : array();

        return array(
            'user' => self::projectCreatedCustomer($user, $firstName, $lastName, $email, $phone !== '' ? $phone : null),
        );
    }

    public function checkPermission(): bool
    {
        return McpPermissions::canWriteCustomers();
    }

    /**
     * @param array<string, mixed> $user
     * @return array<string, mixed>
     */
    public static function projectCreatedCustomer(
        array $user,
        string $fallbackFirstName = '',
        string $fallbackLastName = '',
        ?string $fallbackEmail = null,
        ?string $fallbackPhone = null
    ): array {
        return array(
            'id'        => isset($user['id']) ? McpDataHelper::toInt($user['id']) : 0,
            'firstName' => isset($user['firstName'])
                ? McpDataHelper::toString($user['firstName'], $fallbackFirstName)
                : $fallbackFirstName,
            'lastName'  => isset($user['lastName'])
                ? McpDataHelper::toString($user['lastName'], $fallbackLastName)
                : $fallbackLastName,
            'email'     => array_key_exists('email', $user)
                ? McpDataHelper::toNullableString($user['email'])
                : $fallbackEmail,
            'phone'     => array_key_exists('phone', $user)
                ? McpDataHelper::toNullableString($user['phone'])
                : $fallbackPhone,
            'type'      => isset($user['type']) ? McpDataHelper::toString($user['type'], 'customer') : 'customer',
            'status'    => isset($user['status']) ? McpDataHelper::toString($user['status'], 'visible') : 'visible',
        );
    }
}
