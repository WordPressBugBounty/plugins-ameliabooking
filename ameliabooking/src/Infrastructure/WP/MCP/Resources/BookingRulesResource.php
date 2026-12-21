<?php

/**
 * @copyright © Melograno Ventures. All rights reserved.
 * @licence   See LICENCE.md for license details.
 */

declare(strict_types=1);

namespace AmeliaBooking\Infrastructure\WP\MCP\Resources;

use AmeliaBooking\Infrastructure\WP\MCP\Abilities\AbstractAmeliaAbility;
use AmeliaBooking\Infrastructure\WP\MCP\Abilities\Employee\AddEmployeeAbility;
use AmeliaBooking\Infrastructure\WP\MCP\Support\McpApplicationInvoker;
use AmeliaBooking\Infrastructure\WP\MCP\Support\McpDataHelper;
use AmeliaBooking\Infrastructure\WP\MCP\Support\McpPermissions;
use DateTimeImmutable;
use Throwable;

class BookingRulesResource extends AbstractAmeliaAbility
{
    public const URI = 'amelia://settings/booking-rules';

    public function getName(): string
    {
        return 'amelia/booking-rules';
    }

    protected function getLabel(): string
    {
        return __('Amelia Booking Rules & Company Settings', 'ameliabooking');
    }

    protected function getDescription(): string
    {
        return __(
            'Read-only snapshot of Amelia site timezone, currency, company profile, default working hours,' .
            ' default booking status, slot length, lead-time requirements, and cancellation/reschedule policies.',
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
    protected function getAnnotations(): array
    {
        return array(
            'audience' => array('assistant'),
            'priority' => 0.8,
        );
    }

    /**
     * @return array<string, mixed>
     */
    protected function getMcpMeta(): array
    {
        return array(
            'public'   => true,
            'type'     => 'resource',
            'uri'      => self::URI,
            'mimeType' => 'application/json',
        );
    }

    /**
     * Parameterless MCP resources take no input arguments.
     *
     * @return array<string, mixed>
     */
    protected function getInputSchema(): array
    {
        return array();
    }

    /**
     * @return array<string, mixed>
     */
    protected function getOutputSchema(): array
    {
        return array(
            'type'       => 'object',
            'properties' => array(
                'siteTimeZone'        => array('type' => 'string'),
                'currentSiteDateTime' => array('type' => 'string'),
                'company'             => array(
                    'type'       => 'object',
                    'properties' => array(
                        'name'    => array('type' => array('string', 'null')),
                        'address' => array('type' => array('string', 'null')),
                        'phone'   => array('type' => array('string', 'null')),
                        'email'   => array('type' => array('string', 'null')),
                    ),
                ),
                'payments'            => array(
                    'type'       => 'object',
                    'properties' => array(
                        'currency'            => array('type' => 'string'),
                        'symbol'              => array('type' => 'string'),
                        'priceSymbolPosition' => array('type' => 'string'),
                        'couponsEnabled'      => array('type' => 'boolean'),
                    ),
                ),
                'bookingRules'        => array(
                    'type'       => 'object',
                    'properties' => array(
                        'defaultAppointmentStatus'                         => array('type' => 'string'),
                        'timeSlotLengthSeconds'                            => array('type' => 'integer'),
                        'serviceDurationAsSlot'                            => array('type' => 'boolean'),
                        'bufferTimeInSlot'                                 => array('type' => 'boolean'),
                        'minimumTimeRequirementPriorToBookingSeconds'      => array('type' => 'integer'),
                        'minimumTimeRequirementPriorToCancelingSeconds'    => array('type' => 'integer'),
                        'minimumTimeRequirementPriorToReschedulingSeconds' => array('type' => 'integer'),
                        'numberOfDaysAvailableForBooking'                  => array('type' => 'integer'),
                        'allowCustomerReschedule'                          => array('type' => 'boolean'),
                    ),
                ),
                'companyWeekSchedule' => array(
                    'type'  => 'array',
                    'items' => array(
                        'type'       => 'object',
                        'properties' => array(
                            'dayIndex'     => array('type' => 'integer'),
                            'day'          => array('type' => 'string'),
                            'startTime'    => array('type' => 'string'),
                            'endTime'      => array('type' => 'string'),
                            'periodsCount' => array('type' => 'integer'),
                            'breaksCount'  => array('type' => 'integer'),
                        ),
                    ),
                ),
            ),
        );
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function execute(array $input = array()): array
    {
        $tz  = wp_timezone();
        $now = new DateTimeImmutable('now', $tz);

        $general      = array();
        $payments     = array();
        $company      = array();
        $roles        = array();
        $weekSchedule = array();

        try {
            $container = McpApplicationInvoker::getContainer();
            if ($container->has('domain.settings.service')) {
                $settingsService = $container->get('domain.settings.service');
                $generalRaw      = $settingsService->getCategorySettings('general');
                $paymentsRaw     = $settingsService->getCategorySettings('payments');
                $companyRaw      = $settingsService->getCategorySettings('company');
                $rolesRaw        = $settingsService->getCategorySettings('roles');
                $scheduleRaw     = $settingsService->getCategorySettings('weekSchedule');

                $general      = is_array($generalRaw) ? $generalRaw : array();
                $payments     = is_array($paymentsRaw) ? $paymentsRaw : array();
                $company      = is_array($companyRaw) ? $companyRaw : array();
                $roles        = is_array($rolesRaw) ? $rolesRaw : array();
                $weekSchedule = is_array($scheduleRaw) ? $scheduleRaw : array();
            }
        } catch (Throwable $e) {
            // Return clean defaults if settings storage is unavailable.
        }

        return self::projectBookingRules(
            $tz->getName(),
            $now->format('Y-m-d H:i:s'),
            $general,
            $payments,
            $company,
            $roles,
            $weekSchedule,
            McpPermissions::isCouponsAvailable()
        );
    }

    public function checkPermission(): bool
    {
        return McpPermissions::canReadBookingRulesResource();
    }

    /**
     * @param array<string, mixed> $general
     * @param array<string, mixed> $payments
     * @param array<string, mixed> $company
     * @param array<string, mixed> $roles
     * @param array<int, mixed>    $weekSchedule
     * @param bool|null            $couponsAvailable
     * @return array<string, mixed>
     */
    public static function projectBookingRules(
        string $siteTimeZone,
        string $currentSiteDateTime,
        array $general,
        array $payments,
        array $company,
        array $roles,
        array $weekSchedule,
        ?bool $couponsAvailable = null
    ): array {
        $weekDayList    = AddEmployeeAbility::buildWeekDayListFromCompanySettings($weekSchedule, null);
        $couponsEnabled = $couponsAvailable !== null
            ? $couponsAvailable
            : (isset($payments['coupons']) ? McpDataHelper::toBool($payments['coupons'], true) : McpPermissions::isCouponsAvailable());

        return array(
            'siteTimeZone'        => $siteTimeZone,
            'currentSiteDateTime' => $currentSiteDateTime,
            'company'             => array(
                'name'    => isset($company['name']) ? McpDataHelper::toNullableString($company['name']) : null,
                'address' => isset($company['address']) ? McpDataHelper::toNullableString($company['address']) : null,
                'phone'   => isset($company['phone']) ? McpDataHelper::toNullableString($company['phone']) : null,
                'email'   => isset($company['email']) ? McpDataHelper::toNullableString($company['email']) : null,
            ),
            'payments'            => array(
                'currency'            => isset($payments['currency']) ? McpDataHelper::toString($payments['currency'], 'USD') : 'USD',
                'symbol'              => isset($payments['symbol']) ? McpDataHelper::toString($payments['symbol'], '$') : '$',
                'priceSymbolPosition' => isset($payments['priceSymbolPosition'])
                    ? McpDataHelper::toString($payments['priceSymbolPosition'], 'before')
                    : 'before',
                'couponsEnabled'      => $couponsEnabled,
            ),
            'bookingRules'        => array(
                'defaultAppointmentStatus'                         => isset($general['defaultAppointmentStatus'])
                    ? McpDataHelper::toString($general['defaultAppointmentStatus'], 'approved')
                    : 'approved',
                'timeSlotLengthSeconds'                            => isset($general['timeSlotLength'])
                    ? McpDataHelper::toInt($general['timeSlotLength'], 1800)
                    : 1800,
                'serviceDurationAsSlot'                            => isset($general['serviceDurationAsSlot'])
                    ? McpDataHelper::toBool($general['serviceDurationAsSlot'])
                    : false,
                'bufferTimeInSlot'                                 => isset($general['bufferTimeInSlot'])
                    ? McpDataHelper::toBool($general['bufferTimeInSlot'], true)
                    : true,
                'minimumTimeRequirementPriorToBookingSeconds'      => isset($general['minimumTimeRequirementPriorToBooking'])
                    ? McpDataHelper::toInt($general['minimumTimeRequirementPriorToBooking'])
                    : 0,
                'minimumTimeRequirementPriorToCancelingSeconds'    => isset($general['minimumTimeRequirementPriorToCanceling'])
                    ? McpDataHelper::toInt($general['minimumTimeRequirementPriorToCanceling'])
                    : 0,
                'minimumTimeRequirementPriorToReschedulingSeconds' => isset($general['minimumTimeRequirementPriorToRescheduling'])
                    ? McpDataHelper::toInt($general['minimumTimeRequirementPriorToRescheduling'])
                    : 0,
                'numberOfDaysAvailableForBooking'                  => isset($general['numberOfDaysAvailableForBooking'])
                    ? McpDataHelper::toInt($general['numberOfDaysAvailableForBooking'], 365)
                    : 365,
                'allowCustomerReschedule'                          => isset($roles['allowCustomerReschedule'])
                    ? McpDataHelper::toBool($roles['allowCustomerReschedule'])
                    : false,
            ),
            'companyWeekSchedule' => AddEmployeeAbility::summarizeWeekDayList($weekDayList),
        );
    }
}
