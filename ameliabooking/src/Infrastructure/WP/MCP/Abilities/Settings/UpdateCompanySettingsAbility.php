<?php

/**
 * @copyright © Melograno Ventures. All rights reserved.
 * @licence   See LICENCE.md for license details.
 */

declare(strict_types=1);

namespace AmeliaBooking\Infrastructure\WP\MCP\Abilities\Settings;

use AmeliaBooking\Application\Controller\Settings\UpdateSettingsController;
use AmeliaBooking\Infrastructure\WP\MCP\Abilities\AbstractAmeliaAbility;
use AmeliaBooking\Infrastructure\WP\MCP\Abilities\Employee\AddEmployeeAbility;
use AmeliaBooking\Infrastructure\WP\MCP\Support\McpApplicationInvoker;
use AmeliaBooking\Infrastructure\WP\MCP\Support\McpDataHelper;
use AmeliaBooking\Infrastructure\WP\MCP\Support\McpPermissions;
use WP_Error;

class UpdateCompanySettingsAbility extends AbstractAmeliaAbility
{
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

    /** @var array<string, mixed> */
    private const DEFAULT_COMPANY_SETTINGS = array(
        'pictureFullPath'   => '',
        'pictureThumbPath'  => '',
        'name'              => '',
        'address'           => '',
        'addressComponents' => array(),
        'countryCode'       => '',
        'phone'             => '',
        'vat'               => '',
        'countryPhoneIso'   => '',
        'website'           => '',
        'email'             => '',
        'translations'      => '',
    );

    /** @var array<int, string> */
    private const COMPANY_FIELDS = array(
        'name',
        'address',
        'countryCode',
        'phone',
        'countryPhoneIso',
        'email',
        'website',
        'vat',
    );

    public function getName(): string
    {
        return 'amelia/update-company-settings';
    }

    protected function getLabel(): string
    {
        return __('Update Company Profile & Global Working Hours', 'ameliabooking');
    }

    protected function getDescription(): string
    {
        return __(
            'Use when an administrator wants to update the company profile (name, address, phone, email, website,'
            . ' VAT, country code) and/or the global company weekly working hours, shifts, and breaks. Omitted'
            . ' company fields and existing schedule are preserved unless explicitly passed. ALWAYS confirm the'
            . ' exact changes (especially full weekly working days when updating workSchedule) before calling.',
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
                'name'            => array(
                    'type'        => 'string',
                    'description' => 'Company or business display name.',
                ),
                'address'         => array(
                    'type'        => 'string',
                    'description' => 'Company street address.',
                ),
                'countryCode'     => array(
                    'type'        => 'string',
                    'description' => 'Two-letter ISO country code for the company address (e.g. "us", "de", "rs"), or "" to clear.',
                ),
                'phone'           => array(
                    'type'        => 'string',
                    'description' => 'Company contact phone number (e.g. "+12025550143"), or "" to clear.',
                ),
                'countryPhoneIso' => array(
                    'type'        => 'string',
                    'description' => 'Two-letter lowercase ISO country code for the phone number (e.g. "us", "rs"), or "" to clear.',
                ),
                'email'           => array(
                    'type'        => 'string',
                    'description' => 'Company contact email address, or "" to clear.',
                ),
                'website'         => array(
                    'type'        => 'string',
                    'description' => 'Company website URL (including https://), or "" to clear.',
                ),
                'vat'             => array(
                    'type'        => 'string',
                    'description' => 'Company VAT / tax registration number, or "" to clear.',
                ),
                'workSchedule'    => array(
                    'type'        => 'array',
                    'description' => 'Optional complete global company weekly schedule (days omitted become non-working'
                        . ' days; omit workSchedule entirely to keep existing company hours unchanged).',
                    'items'       => array(
                        'type'                 => 'object',
                        'properties'           => array(
                            'day'       => array(
                                'type'        => 'string',
                                'enum'        => array(
                                    'Monday',
                                    'Tuesday',
                                    'Wednesday',
                                    'Thursday',
                                    'Friday',
                                    'Saturday',
                                    'Sunday',
                                ),
                                'description' => 'Day of the week (Monday through Sunday), or pass dayIndex (1-7).',
                            ),
                            'dayIndex'  => array(
                                'type'        => 'integer',
                                'minimum'     => 1,
                                'maximum'     => 7,
                                'description' => 'ISO day index: 1 = Monday ... 7 = Sunday.',
                            ),
                            'startTime' => array(
                                'type'        => 'string',
                                'description' => 'Single-shift start time in HH:mm format (e.g. "09:00"). Ignored when periods[] is provided.',
                            ),
                            'endTime'   => array(
                                'type'        => 'string',
                                'description' => 'Single-shift end time in HH:mm format (e.g. "17:00"). Ignored when periods[] is provided.',
                            ),
                            'periods'   => array(
                                'type'        => 'array',
                                'description' => 'Multiple working shifts for this day (e.g. morning and afternoon shift).',
                                'items'       => array(
                                    'type'                 => 'object',
                                    'properties'           => array(
                                        'startTime' => array('type' => 'string', 'description' => 'HH:mm'),
                                        'endTime'   => array('type' => 'string', 'description' => 'HH:mm'),
                                    ),
                                    'required'             => array('startTime', 'endTime'),
                                    'additionalProperties' => false,
                                ),
                            ),
                            'breaks'    => array(
                                'type'        => 'array',
                                'description' => 'Optional break intervals during the working day.',
                                'items'       => array(
                                    'type'                 => 'object',
                                    'properties'           => array(
                                        'startTime' => array('type' => 'string', 'description' => 'HH:mm'),
                                        'endTime'   => array('type' => 'string', 'description' => 'HH:mm'),
                                    ),
                                    'required'             => array('startTime', 'endTime'),
                                    'additionalProperties' => false,
                                ),
                            ),
                        ),
                        'additionalProperties' => false,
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
                'company'      => array(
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
                'weekSchedule' => array(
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
            ),
        );
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>|WP_Error
     */
    public function execute(array $input)
    {
        $container       = McpApplicationInvoker::getContainer();
        $settingsService = $container->get('domain.settings.service');

        $savedCompanyRaw  = $settingsService->getCategorySettings('company');
        $savedCompany     = is_array($savedCompanyRaw) ? $savedCompanyRaw : array();
        $savedScheduleRaw = $settingsService->getCategorySettings('weekSchedule');
        $savedSchedule    = is_array($savedScheduleRaw) ? $savedScheduleRaw : array();

        $payload = self::buildCompanySettingsUpdatePayload($savedCompany, $input);
        if ($payload instanceof WP_Error) {
            return $payload;
        }

        $data = McpApplicationInvoker::invoke(UpdateSettingsController::class, $payload);
        if ($data instanceof WP_Error) {
            return $data;
        }

        $data            = is_array($data) ? $data : array();
        $updatedSettings = isset($data['settings']) && is_array($data['settings']) ? $data['settings'] : array();

        $finalCompany  = isset($updatedSettings['company']) && is_array($updatedSettings['company'])
            ? $updatedSettings['company']
            : (isset($payload['company']) && is_array($payload['company']) ? $payload['company'] : $savedCompany);
        $finalSchedule = isset($updatedSettings['weekSchedule']) && is_array($updatedSettings['weekSchedule'])
            ? $updatedSettings['weekSchedule']
            : (isset($payload['weekSchedule']) && is_array($payload['weekSchedule']) ? $payload['weekSchedule'] : $savedSchedule);

        return array(
            'company'      => GetSettingsAbility::projectCompany($finalCompany),
            'weekSchedule' => GetSettingsAbility::projectCompanyWeekSchedule($finalSchedule),
        );
    }

    public function checkPermission(): bool
    {
        return McpPermissions::canWriteSettings();
    }

    /**
     * Build a partial UpdateSettingsController payload preserving all untouched company fields.
     *
     * @param array<string, mixed> $savedCompany
     * @param array<string, mixed> $input
     * @return array<string, mixed>|WP_Error
     */
    public static function buildCompanySettingsUpdatePayload(array $savedCompany, array $input)
    {
        $hasCompanyUpdate  = false;
        $hasScheduleUpdate = array_key_exists('workSchedule', $input);

        foreach (self::COMPANY_FIELDS as $field) {
            if (array_key_exists($field, $input)) {
                $hasCompanyUpdate = true;
                break;
            }
        }

        if (!$hasCompanyUpdate && !$hasScheduleUpdate) {
            return new WP_Error(
                'amelia_empty_update',
                __(
                    'Provide at least one company profile field (name, address, countryCode, phone, countryPhoneIso,'
                    . ' email, website, vat) or workSchedule to update.',
                    'ameliabooking'
                ),
                array('status' => 400)
            );
        }

        $payload = array();

        if ($hasCompanyUpdate) {
            $mergedCompany = array_merge(self::DEFAULT_COMPANY_SETTINGS, $savedCompany);

            if (array_key_exists('name', $input)) {
                $mergedCompany['name'] = sanitize_text_field(trim(McpDataHelper::toString($input['name'])));
            }

            if (array_key_exists('address', $input)) {
                $mergedCompany['address'] = sanitize_text_field(trim(McpDataHelper::toString($input['address'])));
            }

            if (array_key_exists('phone', $input)) {
                $mergedCompany['phone'] = sanitize_text_field(trim(McpDataHelper::toString($input['phone'])));
            }

            if (array_key_exists('vat', $input)) {
                $mergedCompany['vat'] = sanitize_text_field(trim(McpDataHelper::toString($input['vat'])));
            }

            if (array_key_exists('countryCode', $input)) {
                $countryCode = strtolower(trim(McpDataHelper::toString($input['countryCode'])));
                if ($countryCode !== '' && !preg_match('/^[a-z]{2}$/', $countryCode)) {
                    return new WP_Error(
                        'amelia_invalid_country_code',
                        __('countryCode must be a 2-letter ISO country code (e.g. "us", "rs") or empty string.', 'ameliabooking'),
                        array('status' => 400)
                    );
                }
                $mergedCompany['countryCode'] = $countryCode;
            }

            if (array_key_exists('countryPhoneIso', $input)) {
                $phoneIso = strtolower(trim(McpDataHelper::toString($input['countryPhoneIso'])));
                if ($phoneIso !== '' && !preg_match('/^[a-z]{2}$/', $phoneIso)) {
                    return new WP_Error(
                        'amelia_invalid_country_code',
                        __('countryPhoneIso must be a 2-letter ISO country code (e.g. "us", "rs") or empty string.', 'ameliabooking'),
                        array('status' => 400)
                    );
                }
                $mergedCompany['countryPhoneIso'] = $phoneIso;
            }

            if (array_key_exists('email', $input)) {
                $rawEmail = trim(McpDataHelper::toString($input['email']));
                if ($rawEmail !== '' && !is_email($rawEmail)) {
                    return new WP_Error(
                        'amelia_invalid_email',
                        __('Please provide a valid company email address or empty string to clear.', 'ameliabooking'),
                        array('status' => 400)
                    );
                }
                $mergedCompany['email'] = $rawEmail !== '' ? sanitize_email($rawEmail) : '';
            }

            if (array_key_exists('website', $input)) {
                $rawWebsite = trim(McpDataHelper::toString($input['website']));
                if ($rawWebsite === '') {
                    $mergedCompany['website'] = '';
                } else {
                    $cleanWebsite = function_exists('sanitize_url') ? sanitize_url($rawWebsite) : $rawWebsite;
                    if (
                        $cleanWebsite === ''
                        || !preg_match('#^https?://#i', $cleanWebsite)
                        || filter_var($cleanWebsite, FILTER_VALIDATE_URL) === false
                    ) {
                        return new WP_Error(
                            'amelia_invalid_url',
                            __('Please provide a valid website URL (e.g. "https://example.com") or empty string to clear.', 'ameliabooking'),
                            array('status' => 400)
                        );
                    }
                    $mergedCompany['website'] = $cleanWebsite;
                }
            }

            $payload['company'] = $mergedCompany;
        }

        if ($hasScheduleUpdate) {
            if (!is_array($input['workSchedule']) || $input['workSchedule'] === array()) {
                return new WP_Error(
                    'amelia_invalid_schedule',
                    __('workSchedule must be a non-empty array of working day entries.', 'ameliabooking'),
                    array('status' => 400)
                );
            }

            $companySchedule = self::buildCompanyWeekScheduleFromInput($input['workSchedule']);
            if ($companySchedule instanceof WP_Error) {
                return $companySchedule;
            }

            $payload['weekSchedule'] = $companySchedule;
        }

        return $payload;
    }

    /**
     * Convert MCP `workSchedule` entries into Amelia's 7-day `settings.weekSchedule` array.
     *
     * @param array<int, mixed> $workSchedule
     * @return array<int, array<string, mixed>>|WP_Error
     */
    public static function buildCompanyWeekScheduleFromInput(array $workSchedule)
    {
        $weekDayList = AddEmployeeAbility::buildWeekDayListFromInput($workSchedule, null);
        if ($weekDayList instanceof WP_Error) {
            return $weekDayList;
        }

        $byDayIndex = array();
        foreach ($weekDayList as $dayEntry) {
            $dayIndex = isset($dayEntry['dayIndex']) ? (int) $dayEntry['dayIndex'] : 0;
            if ($dayIndex < 1 || $dayIndex > 7) {
                continue;
            }
            $byDayIndex[$dayIndex] = $dayEntry;
        }

        $companyWeekSchedule = array();
        foreach (self::DAY_NAMES as $dayIndex => $dayName) {
            if (!isset($byDayIndex[$dayIndex])) {
                $companyWeekSchedule[] = array(
                    'day'     => $dayName,
                    'time'    => array(null, null),
                    'breaks'  => array(),
                    'periods' => array(),
                );
                continue;
            }

            $dayEntry   = $byDayIndex[$dayIndex];
            $rawPeriods = isset($dayEntry['periodList']) && is_array($dayEntry['periodList'])
                ? $dayEntry['periodList']
                : array();
            $rawBreaks  = isset($dayEntry['timeOutList']) && is_array($dayEntry['timeOutList'])
                ? $dayEntry['timeOutList']
                : array();

            $periods = array();
            $prevEnd = null;
            foreach ($rawPeriods as $period) {
                $start = GetSettingsAbility::normalizeShortTime(isset($period['startTime']) ? $period['startTime'] : null);
                $end   = GetSettingsAbility::normalizeShortTime(isset($period['endTime']) ? $period['endTime'] : null);
                if ($start === null || $end === null || $start >= $end) {
                    return new WP_Error(
                        'amelia_invalid_schedule',
                        sprintf(
                            /* translators: %s: weekday name */
                            __('Invalid shift startTime/endTime on %s.', 'ameliabooking'),
                            $dayName
                        ),
                        array('status' => 400)
                    );
                }
                if ($prevEnd !== null && strcmp($start, $prevEnd) < 0) {
                    return new WP_Error(
                        'amelia_invalid_schedule',
                        sprintf(
                            /* translators: %s: weekday name */
                            __('Overlapping working shifts are not allowed on %s.', 'ameliabooking'),
                            $dayName
                        ),
                        array('status' => 400)
                    );
                }
                $periods[] = array('time' => array($start, $end));
                $prevEnd   = $end;
            }

            $dayStart = $periods[0]['time'][0];
            $dayEnd   = $periods[count($periods) - 1]['time'][1];

            $breaks       = array();
            $sortedBreaks = $rawBreaks;
            usort($sortedBreaks, static function (array $a, array $b): int {
                return strcmp((string) $a['startTime'], (string) $b['startTime']);
            });

            $prevBreakEnd = null;
            foreach ($sortedBreaks as $breakItem) {
                $bStart = GetSettingsAbility::normalizeShortTime(
                    isset($breakItem['startTime']) ? $breakItem['startTime'] : null
                );
                $bEnd   = GetSettingsAbility::normalizeShortTime(
                    isset($breakItem['endTime']) ? $breakItem['endTime'] : null
                );
                if ($bStart === null || $bEnd === null || $bStart >= $bEnd) {
                    return new WP_Error(
                        'amelia_invalid_schedule',
                        sprintf(
                            /* translators: %s: weekday name */
                            __('Invalid break startTime/endTime on %s.', 'ameliabooking'),
                            $dayName
                        ),
                        array('status' => 400)
                    );
                }
                if (strcmp($bStart, $dayStart) < 0 || strcmp($bEnd, $dayEnd) > 0) {
                    return new WP_Error(
                        'amelia_invalid_schedule',
                        sprintf(
                            /* translators: %s: weekday name */
                            __('Break interval on %s must fall within the working day hours (%s–%s).', 'ameliabooking'),
                            $dayName,
                            $dayStart,
                            $dayEnd
                        ),
                        array('status' => 400)
                    );
                }
                if ($prevBreakEnd !== null && strcmp($bStart, $prevBreakEnd) < 0) {
                    return new WP_Error(
                        'amelia_invalid_schedule',
                        sprintf(
                            /* translators: %s: weekday name */
                            __('Overlapping break intervals are not allowed on %s.', 'ameliabooking'),
                            $dayName
                        ),
                        array('status' => 400)
                    );
                }
                $breaks[]     = array('time' => array($bStart, $bEnd));
                $prevBreakEnd = $bEnd;
            }

            $companyWeekSchedule[] = array(
                'day'     => $dayName,
                'time'    => array($dayStart, $dayEnd),
                'breaks'  => $breaks,
                'periods' => $periods,
            );
        }

        return $companyWeekSchedule;
    }
}
