<?php

/**
 * @copyright © Melograno Ventures. All rights reserved.
 * @licence   See LICENCE.md for license details.
 */

declare(strict_types=1);

namespace AmeliaBooking\Infrastructure\WP\MCP\Abilities\Settings;

use AmeliaBooking\Application\Controller\Settings\GetSettingsController;
use AmeliaBooking\Infrastructure\Licence\LicenceConstants;
use AmeliaBooking\Infrastructure\WP\MCP\Abilities\AbstractAmeliaAbility;
use AmeliaBooking\Infrastructure\WP\MCP\Abilities\Employee\AddEmployeeAbility;
use AmeliaBooking\Infrastructure\WP\MCP\Support\McpApplicationInvoker;
use AmeliaBooking\Infrastructure\WP\MCP\Support\McpDataHelper;
use AmeliaBooking\Infrastructure\WP\MCP\Support\McpPermissions;
use DateTimeImmutable;
use WP_Error;

class GetSettingsAbility extends AbstractAmeliaAbility
{
    /** @var array<int, string> */
    public const ALLOWED_SECTIONS = array(
        'company',
        'general',
        'payments',
        'weekSchedule',
        'daysOff',
        'roles',
        'featuresIntegrations',
    );

    /** @var array<int, string> */
    private const DAY_NAMES = array(
        1 => 'Monday',
        2 => 'Tuesday',
        3 => 'Wednesday',
        4 => 'Thursday',
        5 => 'Friday',
        6 => 'Saturday',
        7 => 'Sunday',
    );

    /** @var array<int, string> */
    private const KNOWN_FEATURE_CODES = array(
        'coupons',
        'extras',
        'locations',
        'depositPayment',
        'timezones',
        'noShowTag',
        'customFields',
        'customPricing',
        'packages',
        'resources',
        'waitingList',
        'waitingListAppointments',
        'recurringAppointments',
        'recurringEvents',
        'tickets',
        'eTickets',
        'cart',
        'tax',
        'invoices',
        'employeeBadge',
        'ratingsReviews',
        'googleCalendar',
        'outlookCalendar',
        'appleCalendar',
        'zoom',
        'lessonSpace',
        'stripe',
        'payPal',
        'mollie',
        'razorpay',
        'square',
        'wc',
        'barion',
        'whatsapp',
        'mailchimp',
        'webhooks',
        'apis',
        'whiteLabel',
    );

    public function getName(): string
    {
        return 'amelia/get-settings';
    }

    protected function getLabel(): string
    {
        return __('Get Amelia Settings', 'ameliabooking');
    }

    protected function getDescription(): string
    {
        return __(
            'Use when an administrator wants to inspect Amelia configuration: company profile, global weekly working'
            . ' hours (shifts and breaks), company-wide holidays / days off, general booking rules, currency and'
            . ' active payment gateways, role permission flags, and active feature toggles. Never exposes secrets,'
            . ' OAuth tokens, or API keys.',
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
            'properties'           => array(
                'sections' => array(
                    'type'        => 'array',
                    'description' => 'Optional subset of settings sections to return (returns all safe sections when omitted).',
                    'items'       => array(
                        'type' => 'string',
                        'enum' => self::ALLOWED_SECTIONS,
                    ),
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
        $timeIntervalItem = array(
            'type'       => 'object',
            'properties' => array(
                'startTime' => array('type' => 'string'),
                'endTime'   => array('type' => 'string'),
            ),
        );

        return array(
            'type'       => 'object',
            'properties' => array(
                'siteTimeZone'         => array('type' => 'string'),
                'currentSiteDateTime'  => array('type' => 'string'),
                'company'              => array(
                    'type'       => 'object',
                    'properties' => array(
                        'name'            => array('type' => array('string', 'null')),
                        'address'         => array('type' => array('string', 'null')),
                        'countryCode'     => array('type' => array('string', 'null')),
                        'phone'           => array('type' => array('string', 'null')),
                        'countryPhoneIso' => array('type' => array('string', 'null')),
                        'email'           => array('type' => array('string', 'null')),
                        'website'         => array('type' => array('string', 'null')),
                        'vat'             => array('type' => array('string', 'null')),
                    ),
                ),
                'general'              => array(
                    'type'       => 'object',
                    'properties' => array(
                        'defaultAppointmentStatus'                         => array('type' => 'string'),
                        'defaultEventStatus'                               => array('type' => 'string'),
                        'timeSlotLengthSeconds'                            => array('type' => 'integer'),
                        'serviceDurationAsSlot'                            => array('type' => 'boolean'),
                        'bufferTimeInSlot'                                 => array('type' => 'boolean'),
                        'minimumTimeRequirementPriorToBookingSeconds'      => array('type' => 'integer'),
                        'minimumTimeRequirementPriorToCancelingSeconds'    => array('type' => 'integer'),
                        'minimumTimeRequirementPriorToReschedulingSeconds' => array('type' => 'integer'),
                        'numberOfDaysAvailableForBooking'                  => array('type' => 'integer'),
                        'requiredEmailField'                               => array('type' => 'boolean'),
                        'requiredPhoneNumberField'                         => array('type' => 'boolean'),
                        'showClientTimeZone'                               => array('type' => 'boolean'),
                        'addToCalendar'                                    => array('type' => 'boolean'),
                        'redirectUrlAfterAppointment'                      => array('type' => array('string', 'null')),
                    ),
                ),
                'payments'             => array(
                    'type'       => 'object',
                    'properties' => array(
                        'currency'                   => array('type' => 'string'),
                        'symbol'                     => array('type' => 'string'),
                        'priceSymbolPosition'        => array('type' => 'string'),
                        'priceNumberOfDecimals'      => array('type' => 'integer'),
                        'priceSeparator'             => array('type' => 'integer'),
                        'hideCurrencySymbolFrontend' => array('type' => 'boolean'),
                        'defaultPaymentMethod'       => array('type' => 'string'),
                        'onSiteEnabled'              => array('type' => 'boolean'),
                        'couponsEnabled'             => array('type' => 'boolean'),
                        'enabledGateways'            => array(
                            'type'                 => 'object',
                            'additionalProperties' => array('type' => 'boolean'),
                        ),
                    ),
                ),
                'weekSchedule'         => array(
                    'type'  => 'array',
                    'items' => array(
                        'type'       => 'object',
                        'properties' => array(
                            'dayIndex'     => array('type' => 'integer'),
                            'day'          => array('type' => 'string'),
                            'isWorkingDay' => array('type' => 'boolean'),
                            'startTime'    => array('type' => array('string', 'null')),
                            'endTime'      => array('type' => array('string', 'null')),
                            'periods'      => array('type' => 'array', 'items' => $timeIntervalItem),
                            'breaks'       => array('type' => 'array', 'items' => $timeIntervalItem),
                        ),
                    ),
                ),
                'daysOff'              => array(
                    'type'  => 'array',
                    'items' => array(
                        'type'       => 'object',
                        'properties' => array(
                            'id'           => array('type' => 'integer'),
                            'name'         => array('type' => 'string'),
                            'startDate'    => array('type' => 'string'),
                            'endDate'      => array('type' => 'string'),
                            'repeatYearly' => array('type' => 'boolean'),
                        ),
                    ),
                ),
                'roles'                => array(
                    'type'       => 'object',
                    'properties' => array(
                        'allowAdminBookAtAnyTime'   => array('type' => 'boolean'),
                        'allowConfigureSchedule'    => array('type' => 'boolean'),
                        'allowConfigureDaysOff'     => array('type' => 'boolean'),
                        'allowConfigureSpecialDays' => array('type' => 'boolean'),
                        'allowConfigureServices'    => array('type' => 'boolean'),
                        'allowWriteAppointments'    => array('type' => 'boolean'),
                        'allowWriteCustomers'       => array('type' => 'boolean'),
                        'allowWriteEvents'          => array('type' => 'boolean'),
                        'allowCustomerReschedule'   => array('type' => 'boolean'),
                    ),
                ),
                'featuresIntegrations' => array(
                    'type'                 => 'object',
                    'additionalProperties' => array('type' => 'boolean'),
                ),
            ),
        );
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>|WP_Error
     */
    public function execute(array $input = array())
    {
        $requestedSections = self::resolveSections(isset($input['sections']) ? $input['sections'] : null);
        if ($requestedSections instanceof WP_Error) {
            return $requestedSections;
        }

        $data = McpApplicationInvoker::invoke(GetSettingsController::class, array());
        if ($data instanceof WP_Error) {
            return $data;
        }

        $data     = is_array($data) ? $data : array();
        $settings = isset($data['settings']) && is_array($data['settings']) ? $data['settings'] : array();

        $tz  = wp_timezone();
        $now = new DateTimeImmutable('now', $tz);

        return self::projectSafeSettings(
            $settings,
            $requestedSections,
            $tz->getName(),
            $now->format('Y-m-d H:i:s')
        );
    }

    public function checkPermission(): bool
    {
        return McpPermissions::canReadSettings();
    }

    /**
     * @param mixed $rawSections
     * @return array<int, string>|WP_Error
     */
    public static function resolveSections($rawSections)
    {
        if ($rawSections === null || $rawSections === array()) {
            return self::ALLOWED_SECTIONS;
        }

        if (!is_array($rawSections)) {
            return new WP_Error(
                'amelia_invalid_request',
                __('sections must be an array of valid section names.', 'ameliabooking'),
                array('status' => 400)
            );
        }

        $selected = array();
        foreach ($rawSections as $section) {
            $name = McpDataHelper::toString($section);
            if (!in_array($name, self::ALLOWED_SECTIONS, true)) {
                return new WP_Error(
                    'amelia_invalid_request',
                    sprintf(
                        /* translators: 1: invalid section name, 2: comma-separated valid sections */
                        __('Unknown settings section "%1$s". Allowed sections: %2$s.', 'ameliabooking'),
                        $name,
                        implode(', ', self::ALLOWED_SECTIONS)
                    ),
                    array('status' => 400)
                );
            }
            if (!in_array($name, $selected, true)) {
                $selected[] = $name;
            }
        }

        return $selected;
    }

    /**
     * Strictly allowlisted settings projection — never returns secrets, tokens, or credentials.
     *
     * @param array<string, mixed> $settings
     * @param array<int, string>   $sections
     * @return array<string, mixed>
     */
    public static function projectSafeSettings(
        array $settings,
        array $sections,
        string $siteTimeZone,
        string $currentSiteDateTime
    ): array {
        $sectionSet = array_flip($sections);

        $output = array(
            'siteTimeZone'        => $siteTimeZone,
            'currentSiteDateTime' => $currentSiteDateTime,
        );

        if (isset($sectionSet['company'])) {
            $company           = isset($settings['company']) && is_array($settings['company'])
                ? $settings['company']
                : array();
            $output['company'] = self::projectCompany($company);
        }

        if (isset($sectionSet['general'])) {
            $general           = isset($settings['general']) && is_array($settings['general'])
                ? $settings['general']
                : array();
            $output['general'] = self::projectGeneral($general);
        }

        if (isset($sectionSet['payments'])) {
            $payments           = isset($settings['payments']) && is_array($settings['payments'])
                ? $settings['payments']
                : array();
            $output['payments'] = self::projectPayments($payments);
        }

        if (isset($sectionSet['weekSchedule'])) {
            $weekSchedule           = isset($settings['weekSchedule']) && is_array($settings['weekSchedule'])
                ? $settings['weekSchedule']
                : array();
            $output['weekSchedule'] = self::projectCompanyWeekSchedule($weekSchedule);
        }

        if (isset($sectionSet['daysOff'])) {
            $daysOff           = isset($settings['daysOff']) && is_array($settings['daysOff'])
                ? $settings['daysOff']
                : array();
            $output['daysOff'] = ManageCompanyDayOffAbility::projectCompanyDaysOff($daysOff);
        }

        if (isset($sectionSet['roles'])) {
            $roles           = isset($settings['roles']) && is_array($settings['roles'])
                ? $settings['roles']
                : array();
            $output['roles'] = self::projectRoles($roles);
        }

        if (isset($sectionSet['featuresIntegrations'])) {
            $rawFeatures                    = isset($settings['featuresIntegrations'])
                && is_array($settings['featuresIntegrations'])
                ? $settings['featuresIntegrations']
                : array();
            $output['featuresIntegrations'] = self::projectFeaturesIntegrations($rawFeatures);
        }

        return $output;
    }

    /**
     * @param array<string, mixed> $company
     * @return array<string, mixed>
     */
    public static function projectCompany(array $company): array
    {
        return array(
            'name'            => isset($company['name']) ? McpDataHelper::toNullableString($company['name']) : null,
            'address'         => isset($company['address']) ? McpDataHelper::toNullableString($company['address']) : null,
            'countryCode'     => isset($company['countryCode'])
                ? McpDataHelper::toNullableString($company['countryCode'])
                : null,
            'phone'           => isset($company['phone']) ? McpDataHelper::toNullableString($company['phone']) : null,
            'countryPhoneIso' => isset($company['countryPhoneIso'])
                ? McpDataHelper::toNullableString($company['countryPhoneIso'])
                : null,
            'email'           => isset($company['email']) ? McpDataHelper::toNullableString($company['email']) : null,
            'website'         => isset($company['website']) ? McpDataHelper::toNullableString($company['website']) : null,
            'vat'             => isset($company['vat']) ? McpDataHelper::toNullableString($company['vat']) : null,
        );
    }

    /**
     * @param array<string, mixed> $general
     * @return array<string, mixed>
     */
    public static function projectGeneral(array $general): array
    {
        $hasStarter = McpPermissions::hasLicenseAccess(LicenceConstants::STARTER);

        return array(
            'defaultAppointmentStatus'                         => isset($general['defaultAppointmentStatus'])
                ? McpDataHelper::toString($general['defaultAppointmentStatus'], 'approved')
                : 'approved',
            'defaultEventStatus'                               => isset($general['defaultEventStatus'])
                ? McpDataHelper::toString($general['defaultEventStatus'], 'approved')
                : 'approved',
            'timeSlotLengthSeconds'                            => isset($general['timeSlotLength'])
                ? McpDataHelper::toInt($general['timeSlotLength'], 1800)
                : 1800,
            'serviceDurationAsSlot'                            => $hasStarter && isset($general['serviceDurationAsSlot'])
                ? McpDataHelper::toBool($general['serviceDurationAsSlot'])
                : false,
            'bufferTimeInSlot'                                 => $hasStarter && isset($general['bufferTimeInSlot'])
                ? McpDataHelper::toBool($general['bufferTimeInSlot'], true)
                : true,
            'minimumTimeRequirementPriorToBookingSeconds'      => $hasStarter
                && isset($general['minimumTimeRequirementPriorToBooking'])
                ? McpDataHelper::toInt($general['minimumTimeRequirementPriorToBooking'])
                : 0,
            'minimumTimeRequirementPriorToCancelingSeconds'    => $hasStarter
                && isset($general['minimumTimeRequirementPriorToCanceling'])
                ? McpDataHelper::toInt($general['minimumTimeRequirementPriorToCanceling'])
                : 0,
            'minimumTimeRequirementPriorToReschedulingSeconds' => $hasStarter
                && isset($general['minimumTimeRequirementPriorToRescheduling'])
                ? McpDataHelper::toInt($general['minimumTimeRequirementPriorToRescheduling'])
                : 0,
            'numberOfDaysAvailableForBooking'                  => isset($general['numberOfDaysAvailableForBooking'])
                ? McpDataHelper::toInt($general['numberOfDaysAvailableForBooking'], 365)
                : 365,
            'requiredEmailField'                               => isset($general['requiredEmailField'])
                ? McpDataHelper::toBool($general['requiredEmailField'], true)
                : true,
            'requiredPhoneNumberField'                         => isset($general['requiredPhoneNumberField'])
                ? McpDataHelper::toBool($general['requiredPhoneNumberField'])
                : false,
            'showClientTimeZone'                               => isset($general['showClientTimeZone'])
                ? McpDataHelper::toBool($general['showClientTimeZone'])
                : false,
            'addToCalendar'                                    => isset($general['addToCalendar'])
                ? McpDataHelper::toBool($general['addToCalendar'], true)
                : true,
            'redirectUrlAfterAppointment'                      => isset($general['redirectUrlAfterAppointment'])
                ? McpDataHelper::toNullableString($general['redirectUrlAfterAppointment'])
                : null,
        );
    }

    /**
     * @param array<string, mixed> $payments
     * @return array<string, mixed>
     */
    public static function projectPayments(array $payments): array
    {
        $onSiteEnabled = isset($payments['onSite']) ? McpDataHelper::toBool($payments['onSite'], true) : true;
        $gatewayCodes  = array(
            'stripe'   => 'stripe',
            'payPal'   => 'payPal',
            'mollie'   => 'mollie',
            'razorpay' => 'razorpay',
            'square'   => 'square',
            'wc'       => 'wc',
            'barion'   => 'barion',
        );

        $enabledGateways = array('onSite' => $onSiteEnabled);
        foreach ($gatewayCodes as $paymentKey => $featureCode) {
            if (!McpPermissions::hasFeatureLicenseAccess($featureCode)) {
                continue;
            }
            $gatewayConfig                 = isset($payments[$paymentKey]) && is_array($payments[$paymentKey])
                ? $payments[$paymentKey]
                : array();
            $gatewayToggle                 = isset($gatewayConfig['enabled'])
                && McpDataHelper::toBool($gatewayConfig['enabled']);
            $enabledGateways[$paymentKey] = $gatewayToggle && McpPermissions::isFeatureAvailable($featureCode);
        }

        return array(
            'currency'                   => isset($payments['currency'])
                ? McpDataHelper::toString($payments['currency'], 'USD')
                : 'USD',
            'symbol'                     => isset($payments['symbol'])
                ? McpDataHelper::toString($payments['symbol'], '$')
                : '$',
            'priceSymbolPosition'        => isset($payments['priceSymbolPosition'])
                ? McpDataHelper::toString($payments['priceSymbolPosition'], 'before')
                : 'before',
            'priceNumberOfDecimals'      => isset($payments['priceNumberOfDecimals'])
                ? McpDataHelper::toInt($payments['priceNumberOfDecimals'], 2)
                : 2,
            'priceSeparator'             => isset($payments['priceSeparator'])
                ? McpDataHelper::toInt($payments['priceSeparator'], 1)
                : 1,
            'hideCurrencySymbolFrontend' => isset($payments['hideCurrencySymbolFrontend'])
                ? McpDataHelper::toBool($payments['hideCurrencySymbolFrontend'])
                : false,
            'defaultPaymentMethod'       => isset($payments['defaultPaymentMethod'])
                ? McpDataHelper::toString($payments['defaultPaymentMethod'], 'onSite')
                : 'onSite',
            'onSiteEnabled'              => $onSiteEnabled,
            'couponsEnabled'             => McpPermissions::isCouponsAvailable(),
            'enabledGateways'            => $enabledGateways,
        );
    }

    /**
     * Project Amelia's 7-day `settings.weekSchedule` array into a normalized 7-day list with HH:mm intervals.
     *
     * @param mixed $rawWeekSchedule
     * @return array<int, array<string, mixed>>
     */
    public static function projectCompanyWeekSchedule($rawWeekSchedule): array
    {
        $rawList = is_array($rawWeekSchedule) ? array_values($rawWeekSchedule) : array();
        $result  = array();

        foreach (self::DAY_NAMES as $dayIndex => $dayName) {
            $scheduleDay = isset($rawList[$dayIndex - 1]) && is_array($rawList[$dayIndex - 1])
                ? $rawList[$dayIndex - 1]
                : array();

            $periods = array();
            if (!empty($scheduleDay['periods']) && is_array($scheduleDay['periods'])) {
                foreach ($scheduleDay['periods'] as $period) {
                    if (!is_array($period) || empty($period['time']) || !is_array($period['time'])) {
                        continue;
                    }
                    $times = array_values($period['time']);
                    $start = self::normalizeShortTime(isset($times[0]) ? $times[0] : null);
                    $end   = self::normalizeShortTime(isset($times[1]) ? $times[1] : null);
                    if ($start !== null && $end !== null && $start < $end) {
                        $periods[] = array(
                            'startTime' => $start,
                            'endTime'   => $end,
                        );
                    }
                }
            }

            if ($periods === array() && !empty($scheduleDay['time']) && is_array($scheduleDay['time'])) {
                $times = array_values($scheduleDay['time']);
                $start = self::normalizeShortTime(isset($times[0]) ? $times[0] : null);
                $end   = self::normalizeShortTime(isset($times[1]) ? $times[1] : null);
                if ($start !== null && $end !== null && $start < $end) {
                    $periods[] = array(
                        'startTime' => $start,
                        'endTime'   => $end,
                    );
                }
            }

            usort($periods, static function (array $a, array $b): int {
                return strcmp($a['startTime'], $b['startTime']);
            });

            $breaks = array();
            if ($periods !== array() && !empty($scheduleDay['breaks']) && is_array($scheduleDay['breaks'])) {
                foreach ($scheduleDay['breaks'] as $breakItem) {
                    if (!is_array($breakItem) || empty($breakItem['time']) || !is_array($breakItem['time'])) {
                        continue;
                    }
                    $times = array_values($breakItem['time']);
                    $start = self::normalizeShortTime(isset($times[0]) ? $times[0] : null);
                    $end   = self::normalizeShortTime(isset($times[1]) ? $times[1] : null);
                    if ($start !== null && $end !== null && $start < $end) {
                        $breaks[] = array(
                            'startTime' => $start,
                            'endTime'   => $end,
                        );
                    }
                }

                usort($breaks, static function (array $a, array $b): int {
                    return strcmp($a['startTime'], $b['startTime']);
                });
            }

            $isWorkingDay = $periods !== array();
            $lastPeriod   = $isWorkingDay ? $periods[count($periods) - 1] : null;

            $result[] = array(
                'dayIndex'     => $dayIndex,
                'day'          => $dayName,
                'isWorkingDay' => $isWorkingDay,
                'startTime'    => $isWorkingDay ? $periods[0]['startTime'] : null,
                'endTime'      => $lastPeriod !== null ? $lastPeriod['endTime'] : null,
                'periods'      => $periods,
                'breaks'       => $breaks,
            );
        }

        return $result;
    }

    /**
     * @param array<string, mixed> $roles
     * @return array<string, bool>
     */
    public static function projectRoles(array $roles): array
    {
        return array(
            'allowAdminBookAtAnyTime'   => isset($roles['allowAdminBookAtAnyTime'])
                ? McpDataHelper::toBool($roles['allowAdminBookAtAnyTime'])
                : false,
            'allowConfigureSchedule'    => isset($roles['allowConfigureSchedule'])
                ? McpDataHelper::toBool($roles['allowConfigureSchedule'])
                : false,
            'allowConfigureDaysOff'     => isset($roles['allowConfigureDaysOff'])
                ? McpDataHelper::toBool($roles['allowConfigureDaysOff'])
                : false,
            'allowConfigureSpecialDays' => isset($roles['allowConfigureSpecialDays'])
                ? McpDataHelper::toBool($roles['allowConfigureSpecialDays'])
                : false,
            'allowConfigureServices'    => isset($roles['allowConfigureServices'])
                ? McpDataHelper::toBool($roles['allowConfigureServices'])
                : false,
            'allowWriteAppointments'    => isset($roles['allowWriteAppointments'])
                ? McpDataHelper::toBool($roles['allowWriteAppointments'])
                : false,
            'allowWriteCustomers'       => isset($roles['allowWriteCustomers'])
                ? McpDataHelper::toBool($roles['allowWriteCustomers'])
                : false,
            'allowWriteEvents'          => isset($roles['allowWriteEvents'])
                ? McpDataHelper::toBool($roles['allowWriteEvents'])
                : false,
            'allowCustomerReschedule'   => isset($roles['allowCustomerReschedule'])
                ? McpDataHelper::toBool($roles['allowCustomerReschedule'])
                : false,
        );
    }

    /**
     * @param array<string, mixed> $rawFeatures
     * @return array<string, bool>
     */
    public static function projectFeaturesIntegrations(array $rawFeatures): array
    {
        $codes = self::KNOWN_FEATURE_CODES;
        foreach (array_keys($rawFeatures) as $rawKey) {
            if ($rawKey !== '' && !in_array($rawKey, $codes, true)) {
                $codes[] = $rawKey;
            }
        }

        $projected = array();
        foreach ($codes as $code) {
            if (!McpPermissions::hasFeatureLicenseAccess($code)) {
                continue;
            }

            if (
                isset($rawFeatures[$code])
                && is_array($rawFeatures[$code])
                && array_key_exists('enabled', $rawFeatures[$code])
            ) {
                $projected[$code] = McpDataHelper::toBool($rawFeatures[$code]['enabled']);
                continue;
            }

            $projected[$code] = McpPermissions::isFeatureAvailable($code);
        }

        return $projected;
    }

    /**
     * Normalize "HH:mm" or "HH:mm:ss" into 5-character "HH:mm" format.
     *
     * @param mixed $value
     */
    public static function normalizeShortTime($value): ?string
    {
        $normalized = AddEmployeeAbility::normalizeTime($value);
        if ($normalized === null) {
            return null;
        }

        return substr($normalized, 0, 5);
    }
}
