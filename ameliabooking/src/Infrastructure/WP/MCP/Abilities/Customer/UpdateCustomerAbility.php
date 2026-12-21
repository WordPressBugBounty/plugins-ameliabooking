<?php

/**
 * @copyright © Melograno Ventures. All rights reserved.
 * @licence   See LICENCE.md for license details.
 */

declare(strict_types=1);

namespace AmeliaBooking\Infrastructure\WP\MCP\Abilities\Customer;

use AmeliaBooking\Application\Controller\User\Customer\UpdateCustomerController;
use AmeliaBooking\Domain\Entity\User\Customer;
use AmeliaBooking\Infrastructure\Common\Exceptions\NotFoundException;
use AmeliaBooking\Infrastructure\WP\MCP\Abilities\AbstractAmeliaAbility;
use AmeliaBooking\Infrastructure\WP\MCP\Support\McpApplicationInvoker;
use AmeliaBooking\Infrastructure\WP\MCP\Support\McpDataHelper;
use AmeliaBooking\Infrastructure\WP\MCP\Support\McpPermissions;
use WP_Error;

class UpdateCustomerAbility extends AbstractAmeliaAbility
{
    private const UPDATABLE_FIELDS = array(
        'firstName',
        'lastName',
        'email',
        'phone',
        'countryPhoneIso',
        'gender',
        'birthday',
        'note',
        'status',
    );

    public function getName(): string
    {
        return 'amelia/update-customer';
    }

    protected function getLabel(): string
    {
        return __('Update Customer', 'ameliabooking');
    }

    protected function getDescription(): string
    {
        return __(
            'Use when the user wants to update an existing customer\'s contact details, name, birthday,' .
            ' internal notes, or visibility status. Omitted fields are preserved automatically.' .
            ' Use amelia/list-customers first to find customerId, and confirm changes with the user before calling.',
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
                'customerId'      => array(
                    'type'        => 'integer',
                    'minimum'     => 1,
                    'description' => 'Customer ID to update (required). Use amelia/list-customers to find IDs.',
                ),
                'firstName'       => array(
                    'type'        => 'string',
                    'description' => 'Updated first name (optional).',
                ),
                'lastName'        => array(
                    'type'        => 'string',
                    'description' => 'Updated last name (optional).',
                ),
                'email'           => array(
                    'type'        => 'string',
                    'description' => 'Updated email address (optional, must be valid email).',
                ),
                'phone'           => array(
                    'type'        => 'string',
                    'description' => 'Updated phone number (optional; pass "" to clear existing phone).',
                ),
                'countryPhoneIso' => array(
                    'type'        => 'string',
                    'description' => 'Two-letter ISO country code for phone (optional, e.g. "rs", "us").',
                ),
                'gender'          => array(
                    'type'        => 'string',
                    'enum'        => array('male', 'female', ''),
                    'description' => 'Customer gender ("male", "female", or "" to clear).',
                ),
                'birthday'        => array(
                    'type'        => 'string',
                    'description' => 'Birthday in YYYY-MM-DD format (or "" to clear).',
                ),
                'note'            => array(
                    'type'        => 'string',
                    'description' => 'Internal staff note for this customer (or "" to clear).',
                ),
                'status'          => array(
                    'type'        => 'string',
                    'enum'        => array('visible', 'hidden'),
                    'description' => 'Customer status ("visible" or "hidden").',
                ),
            ),
            'required'             => array('customerId'),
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
                        'id'              => array('type' => 'integer'),
                        'firstName'       => array('type' => 'string'),
                        'lastName'        => array('type' => 'string'),
                        'email'           => array('type' => array('string', 'null')),
                        'phone'           => array('type' => array('string', 'null')),
                        'countryPhoneIso' => array('type' => array('string', 'null')),
                        'gender'          => array('type' => array('string', 'null')),
                        'birthday'        => array('type' => array('string', 'null')),
                        'note'            => array('type' => array('string', 'null')),
                        'status'          => array('type' => 'string'),
                        'wpUserId'        => array('type' => array('integer', 'null')),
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
        $customerId = isset($input['customerId']) ? McpDataHelper::toInt($input['customerId']) : 0;
        if ($customerId <= 0) {
            return new WP_Error(
                'amelia_invalid_customer',
                __('Valid customerId (>0) is required.', 'ameliabooking'),
                array('status' => 400)
            );
        }

        $providedFields = array();
        foreach (self::UPDATABLE_FIELDS as $field) {
            if (array_key_exists($field, $input)) {
                $providedFields[] = $field;
            }
        }

        if ($providedFields === array()) {
            return new WP_Error(
                'amelia_invalid_customer',
                __('Provide at least one customer field to update (firstName, lastName, email, phone, gender, birthday, note, status).', 'ameliabooking'),
                array('status' => 400)
            );
        }

        try {
            $existing = McpApplicationInvoker::getContainer()
                ->get('domain.users.repository')
                ->getById($customerId);
            if (!$existing instanceof Customer) {
                throw new NotFoundException('Customer not found');
            }
        } catch (NotFoundException $e) {
            return new WP_Error(
                'amelia_not_found',
                sprintf(
                    /* translators: %d: customer ID */
                    __('Customer ID %d not found. Use amelia/list-customers to find valid IDs.', 'ameliabooking'),
                    $customerId
                ),
                array('status' => 404)
            );
        }

        $merged = self::buildMergedCustomerPayload($existing->toArray(), $input);
        if ($merged instanceof WP_Error) {
            return $merged;
        }

        $data = McpApplicationInvoker::invoke(
            UpdateCustomerController::class,
            $merged,
            array('id' => $customerId)
        );

        if ($data instanceof WP_Error) {
            return $data;
        }

        $data    = is_array($data) ? $data : array();
        $rawUser = isset($data['user']) && is_array($data['user']) ? $data['user'] : $merged;

        $user = GetCustomerAbility::projectCustomerDetails($rawUser);
        if (McpPermissions::isProvider()) {
            // Same rule as amelia/list-customers: employees do not get the internal note back.
            $user['note'] = null;
        }

        return array(
            'user'          => $user,
            'updatedFields' => $providedFields,
        );
    }

    public function checkPermission(): bool
    {
        return McpPermissions::canWriteCustomers();
    }

    /**
     * Merge partial MCP update input onto existing Customer::toArray() data so
     * UpdateCustomerCommandHandler never clears omitted phone, birthday, or note fields.
     *
     * @param array<string, mixed> $existingData
     * @param array<string, mixed> $input
     * @return array<string, mixed>|WP_Error
     */
    public static function buildMergedCustomerPayload(array $existingData, array $input)
    {
        $existingBirthday = isset($existingData['birthday'])
            ? GetCustomerAbility::normalizeBirthdayValue($existingData['birthday'])
            : null;

        $payload = array(
            'status'          => isset($existingData['status']) ? McpDataHelper::toString($existingData['status'], 'visible') : 'visible',
            'firstName'       => isset($existingData['firstName']) ? McpDataHelper::toString($existingData['firstName']) : '',
            'lastName'        => isset($existingData['lastName']) ? McpDataHelper::toString($existingData['lastName']) : '',
            'email'           => isset($existingData['email']) ? McpDataHelper::toString($existingData['email']) : '',
            'phone'           => isset($existingData['phone']) ? McpDataHelper::toString($existingData['phone']) : '',
            'countryPhoneIso' => isset($existingData['countryPhoneIso']) ? McpDataHelper::toNullableString($existingData['countryPhoneIso']) : null,
            'gender'          => isset($existingData['gender']) ? McpDataHelper::toNullableString($existingData['gender']) : null,
            'birthday'        => $existingBirthday,
            'note'            => isset($existingData['note']) ? McpDataHelper::toNullableString($existingData['note']) : null,
            'externalId'      => isset($existingData['externalId']) ? McpDataHelper::toNullableId($existingData['externalId']) : null,
            'translations'    => isset($existingData['translations']) ? McpDataHelper::toNullableString($existingData['translations']) : null,
            'customFields'    => isset($existingData['customFields']) ? $existingData['customFields'] : null,
        );

        if (array_key_exists('firstName', $input)) {
            if (!is_string($input['firstName'])) {
                return new WP_Error('amelia_invalid_customer', __('firstName must be a non-empty string.', 'ameliabooking'), array('status' => 400));
            }
            $firstName = sanitize_text_field(trim($input['firstName']));
            if ($firstName === '') {
                return new WP_Error('amelia_invalid_customer', __('firstName cannot be empty.', 'ameliabooking'), array('status' => 400));
            }
            $payload['firstName'] = $firstName;
        }

        if (array_key_exists('lastName', $input)) {
            if (!is_string($input['lastName'])) {
                return new WP_Error('amelia_invalid_customer', __('lastName must be a non-empty string.', 'ameliabooking'), array('status' => 400));
            }
            $lastName = sanitize_text_field(trim($input['lastName']));
            if ($lastName === '') {
                return new WP_Error('amelia_invalid_customer', __('lastName cannot be empty.', 'ameliabooking'), array('status' => 400));
            }
            $payload['lastName'] = $lastName;
        }

        if (array_key_exists('email', $input)) {
            if (!is_string($input['email'])) {
                return new WP_Error('amelia_invalid_customer', __('email must be a valid email address.', 'ameliabooking'), array('status' => 400));
            }
            $email = sanitize_email(trim($input['email']));
            if ($email === '' || !is_email($email)) {
                return new WP_Error('amelia_invalid_customer', __('email must be a valid email address.', 'ameliabooking'), array('status' => 400));
            }
            $payload['email'] = $email;
        }

        if (array_key_exists('phone', $input)) {
            if (!is_string($input['phone'])) {
                return new WP_Error('amelia_invalid_customer', __('phone must be a string.', 'ameliabooking'), array('status' => 400));
            }
            $payload['phone'] = sanitize_text_field(trim($input['phone']));
            if ($payload['phone'] === '') {
                $payload['countryPhoneIso'] = null;
            }
        }

        if (array_key_exists('countryPhoneIso', $input)) {
            if (!is_string($input['countryPhoneIso'])) {
                return new WP_Error('amelia_invalid_customer', __('countryPhoneIso must be a string.', 'ameliabooking'), array('status' => 400));
            }
            $iso                        = strtolower(sanitize_text_field(trim($input['countryPhoneIso'])));
            $payload['countryPhoneIso'] = $iso !== '' ? $iso : null;
        }

        if (array_key_exists('gender', $input)) {
            if (!is_string($input['gender']) || !in_array($input['gender'], array('male', 'female', ''), true)) {
                return new WP_Error(
                    'amelia_invalid_customer',
                    __('gender must be "male", "female", or "".', 'ameliabooking'),
                    array('status' => 400)
                );
            }
            $payload['gender'] = $input['gender'] !== '' ? $input['gender'] : null;
        }

        if (array_key_exists('birthday', $input)) {
            if (!is_string($input['birthday'])) {
                return new WP_Error('amelia_invalid_customer', __('birthday must be YYYY-MM-DD or "".', 'ameliabooking'), array('status' => 400));
            }
            $birthday = trim($input['birthday']);
            if ($birthday === '') {
                $payload['birthday'] = null;
            } else {
                if (McpDataHelper::parseDateTime($birthday, 'Y-m-d', wp_timezone()) === null) {
                    return new WP_Error(
                        'amelia_invalid_customer',
                        __('birthday must be a valid date in YYYY-MM-DD format.', 'ameliabooking'),
                        array('status' => 400)
                    );
                }
                $payload['birthday'] = $birthday;
            }
        }

        if (array_key_exists('note', $input)) {
            if (!is_string($input['note'])) {
                return new WP_Error('amelia_invalid_customer', __('note must be a string.', 'ameliabooking'), array('status' => 400));
            }
            $note            = sanitize_textarea_field($input['note']);
            $payload['note'] = $note !== '' ? $note : null;
        }

        if (array_key_exists('status', $input)) {
            if (!is_string($input['status']) || !in_array($input['status'], array('visible', 'hidden'), true)) {
                return new WP_Error('amelia_invalid_customer', __('status must be "visible" or "hidden".', 'ameliabooking'), array('status' => 400));
            }
            $payload['status'] = $input['status'];
        }

        return $payload;
    }
}
