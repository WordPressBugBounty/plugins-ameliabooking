<?php

/**
 * @copyright © Melograno Ventures. All rights reserved.
 * @licence   See LICENCE.md for license details.
 */

declare(strict_types=1);

namespace AmeliaBooking\Infrastructure\WP\MCP\Abilities\Customer;

use AmeliaBooking\Application\Controller\User\Customer\GetCustomerController;
use AmeliaBooking\Domain\Entity\User\Customer;
use AmeliaBooking\Infrastructure\Common\Exceptions\NotFoundException;
use AmeliaBooking\Infrastructure\WP\MCP\Abilities\AbstractAmeliaAbility;
use AmeliaBooking\Infrastructure\WP\MCP\Resources\CustomerPreviewAppResource;
use AmeliaBooking\Infrastructure\WP\MCP\Support\McpApplicationInvoker;
use AmeliaBooking\Infrastructure\WP\MCP\Support\McpDataHelper;
use AmeliaBooking\Infrastructure\WP\MCP\Support\McpPermissions;
use DateTimeImmutable;
use DateTimeInterface;
use Throwable;
use WP_Error;

class GetCustomerAbility extends AbstractAmeliaAbility
{
    public function getName(): string
    {
        return 'amelia/get-customer';
    }

    protected function getLabel(): string
    {
        return __('Get Customer', 'ameliabooking');
    }

    protected function getDescription(): string
    {
        return __(
            'Use when the user asks for full profile details, contact information, internal notes, birthday,' .
            ' or booking history summary of a specific customer. Use amelia/list-customers first to find customerId.',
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
        return CustomerPreviewAppResource::toolMeta();
    }

    /**
     * @return array<string, mixed>
     */
    protected function getInputSchema(): array
    {
        return array(
            'type'                 => 'object',
            'properties'           => array(
                'customerId' => array(
                    'type'        => 'integer',
                    'minimum'     => 1,
                    'description' => 'Customer ID (required). Use amelia/list-customers to find IDs.',
                ),
                'language'   => CustomerPreviewAppResource::languageSchemaProperty(),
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
                'user'         => array(
                    'type'       => 'object',
                    'properties' => array(
                        'id'              => array('type' => 'integer'),
                        'firstName'       => array('type' => 'string'),
                        'lastName'        => array('type' => 'string'),
                        'email'           => array('type' => array('string', 'null')),
                        'phone'           => array('type' => array('string', 'null')),
                        'countryPhoneIso' => array('type' => array('string', 'null')),
                        'gender'          => array('type' => array('string', 'null')),
                        'birthday'        => array('type' => array('string', 'null'), 'description' => 'YYYY-MM-DD or null'),
                        'note'            => array('type' => array('string', 'null')),
                        'status'          => array('type' => 'string'),
                        'wpUserId'        => array('type' => array('integer', 'null')),
                    ),
                ),
                'bookingStats' => array(
                    'type'       => 'object',
                    'properties' => array(
                        'totalBookings'        => array('type' => 'integer'),
                        'appointmentBookings'  => array('type' => 'integer'),
                        'eventBookings'        => array('type' => 'integer'),
                        'pendingAppointments'  => array('type' => 'integer'),
                        'packagePurchases'     => array('type' => 'integer'),
                        'lastBooking'          => array('type' => array('string', 'null')),
                        'daysSinceLastBooking' => array('type' => array('integer', 'null')),
                        'noShowCount'          => array('type' => 'integer'),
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
        $customerId = isset($input['customerId']) ? McpDataHelper::toInt($input['customerId']) : 0;
        if ($customerId <= 0) {
            return new WP_Error(
                'amelia_invalid_request',
                __('Valid customerId (>0) is required.', 'ameliabooking'),
                array('status' => 400)
            );
        }

        $container = McpApplicationInvoker::getContainer();

        try {
            $existing = $container->get('domain.users.repository')->getById($customerId);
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

        $data = McpApplicationInvoker::invoke(
            GetCustomerController::class,
            array(),
            array('id' => $customerId),
            'GET'
        );

        if ($data instanceof WP_Error) {
            return $data;
        }

        $data    = is_array($data) ? $data : array();
        $rawUser = isset($data['user']) && is_array($data['user']) ? $data['user'] : array();
        $stats   = self::fetchBookingStats($customerId);

        return array(
            'user'         => self::projectCustomerDetails($rawUser),
            'bookingStats' => $stats,
        );
    }

    public function checkPermission(): bool
    {
        return McpPermissions::canReadCustomerDetails();
    }

    /**
     * @param mixed $rawBirthday
     */
    public static function normalizeBirthdayValue($rawBirthday): ?string
    {
        if ($rawBirthday instanceof DateTimeInterface) {
            return $rawBirthday->format('Y-m-d');
        }

        if (is_array($rawBirthday) && isset($rawBirthday['date']) && is_string($rawBirthday['date'])) {
            $rawBirthday = $rawBirthday['date'];
        }

        $birthday = McpDataHelper::toNullableString($rawBirthday);
        if ($birthday !== null && strlen($birthday) >= 10) {
            return substr($birthday, 0, 10);
        }

        return $birthday;
    }

    /**
     * @param array<string, mixed> $user
     * @return array<string, mixed>
     */
    public static function projectCustomerDetails(array $user): array
    {
        $birthday = isset($user['birthday']) ? self::normalizeBirthdayValue($user['birthday']) : null;

        return array(
            'id'              => isset($user['id']) ? McpDataHelper::toInt($user['id']) : 0,
            'firstName'       => isset($user['firstName']) ? McpDataHelper::toString($user['firstName']) : '',
            'lastName'        => isset($user['lastName']) ? McpDataHelper::toString($user['lastName']) : '',
            'email'           => isset($user['email']) ? McpDataHelper::toNullableString($user['email']) : null,
            'phone'           => isset($user['phone']) ? McpDataHelper::toNullableString($user['phone']) : null,
            'countryPhoneIso' => isset($user['countryPhoneIso']) ? McpDataHelper::toNullableString($user['countryPhoneIso']) : null,
            'gender'          => isset($user['gender']) ? McpDataHelper::toNullableString($user['gender']) : null,
            'birthday'        => $birthday,
            'note'            => isset($user['note']) ? McpDataHelper::toNullableString($user['note']) : null,
            'status'          => isset($user['status']) ? McpDataHelper::toString($user['status'], 'visible') : 'visible',
            'wpUserId'        => isset($user['externalId']) ? McpDataHelper::toNullableId($user['externalId']) : null,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private static function fetchBookingStats(int $customerId): array
    {
        $default = array(
            'totalBookings'        => 0,
            'appointmentBookings'  => 0,
            'eventBookings'        => 0,
            'pendingAppointments'  => 0,
            'packagePurchases'     => 0,
            'lastBooking'          => null,
            'daysSinceLastBooking' => null,
            'noShowCount'          => 0,
        );

        $container = McpApplicationInvoker::getContainer();
        if (!$container->has('domain.users.customers.repository')) {
            return $default;
        }

        try {
            $rows = $container->get('domain.users.customers.repository')->getFiltered(
                array(
                    'ignoredBookings' => false,
                    'customers'       => array($customerId),
                ),
                null
            );

            if (!is_array($rows) || !isset($rows[$customerId]) || !is_array($rows[$customerId])) {
                return $default;
            }
        } catch (Throwable $e) {
            return $default;
        }

        $noShowCount = 0;
        if (McpPermissions::isNoShowAvailable() && $container->has('domain.booking.customerBooking.repository')) {
            try {
                $noShowMap = $container->get('domain.booking.customerBooking.repository')
                    ->countByNoShowStatus(array($customerId));
                if (is_array($noShowMap) && isset($noShowMap[$customerId]['count'])) {
                    $noShowCount = max(0, McpDataHelper::toInt($noShowMap[$customerId]['count']));
                }
            } catch (Throwable $e) {
                $noShowCount = 0;
            }
        }

        return self::projectBookingStats($rows[$customerId], $noShowCount);
    }

    /**
     * @param array<string, mixed>   $row
     * @param int                    $noShowCount
     * @param DateTimeImmutable|null $today
     * @return array<string, mixed>
     */
    public static function projectBookingStats(array $row, int $noShowCount = 0, ?DateTimeImmutable $today = null): array
    {
        $lastBooking = isset($row['lastBooking']) ? McpDataHelper::toNullableString($row['lastBooking']) : null;

        return array(
            'totalBookings'        => isset($row['totalBookings']) ? McpDataHelper::toInt($row['totalBookings']) : 0,
            'appointmentBookings'  => isset($row['countAppointmentBookings']) ? McpDataHelper::toInt($row['countAppointmentBookings']) : 0,
            'eventBookings'        => isset($row['countEventBookings']) ? McpDataHelper::toInt($row['countEventBookings']) : 0,
            'pendingAppointments'  => isset($row['countPendingAppointments']) ? McpDataHelper::toInt($row['countPendingAppointments']) : 0,
            'packagePurchases'     => isset($row['countPackagePurchases']) ? McpDataHelper::toInt($row['countPackagePurchases']) : 0,
            'lastBooking'          => $lastBooking,
            'daysSinceLastBooking' => ListCustomersAbility::computeDaysSinceLastBooking($lastBooking, $today),
            'noShowCount'          => McpPermissions::isNoShowAvailable() ? max(0, $noShowCount) : 0,
        );
    }
}
