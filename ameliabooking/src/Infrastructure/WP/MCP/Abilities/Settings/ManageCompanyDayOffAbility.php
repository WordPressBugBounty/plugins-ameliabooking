<?php

/**
 * @copyright © Melograno Ventures. All rights reserved.
 * @licence   See LICENCE.md for license details.
 */

declare(strict_types=1);

namespace AmeliaBooking\Infrastructure\WP\MCP\Abilities\Settings;

use AmeliaBooking\Application\Controller\Settings\UpdateSettingsController;
use AmeliaBooking\Infrastructure\WP\MCP\Abilities\AbstractAmeliaAbility;
use AmeliaBooking\Infrastructure\WP\MCP\Support\McpApplicationInvoker;
use AmeliaBooking\Infrastructure\WP\MCP\Support\McpDataHelper;
use AmeliaBooking\Infrastructure\WP\MCP\Support\McpPermissions;
use WP_Error;

class ManageCompanyDayOffAbility extends AbstractAmeliaAbility
{
    public function getName(): string
    {
        return 'amelia/manage-company-day-off';
    }

    protected function getLabel(): string
    {
        return __('Manage Company Holiday / Day Off', 'ameliabooking');
    }

    protected function getDescription(): string
    {
        return __(
            'Use when an administrator wants to add, update, or remove a company-wide holiday or day off that'
            . ' applies across all employees (for a single employee\'s personal vacation, use amelia/manage-day-off).'
            . ' Use amelia/get-settings first to inspect existing company daysOff IDs before updating or removing.'
            . ' ALWAYS confirm the holiday name, dates, repeatYearly flag, and action with the user before calling.',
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
                'action'       => array(
                    'type'        => 'string',
                    'enum'        => array('add', 'update', 'remove'),
                    'description' => 'Operation to perform: "add" (default), "update", or "remove".',
                ),
                'dayOffId'     => array(
                    'type'        => 'integer',
                    'minimum'     => 1,
                    'description' => 'Existing company dayOff ID from amelia/get-settings (required when action is "update" or "remove").',
                ),
                'name'         => array(
                    'type'        => 'string',
                    'description' => 'Holiday or closure name (e.g. "New Year\'s Day", "Company Retreat"; required when action is "add").',
                ),
                'startDate'    => array(
                    'type'        => 'string',
                    'pattern'     => '^\d{4}-\d{2}-\d{2}$',
                    'description' => 'Start date in YYYY-MM-DD format (required when action is "add").',
                ),
                'endDate'      => array(
                    'type'        => 'string',
                    'pattern'     => '^\d{4}-\d{2}-\d{2}$',
                    'description' => 'Inclusive end date in YYYY-MM-DD format (defaults to startDate when action is "add").',
                ),
                'repeatYearly' => array(
                    'type'        => 'boolean',
                    'description' => 'Whether this company holiday repeats every year on the same dates. Default: false.',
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
                'action'   => array('type' => 'string', 'enum' => array('added', 'updated', 'removed')),
                'dayOffId' => array('type' => 'integer'),
                'daysOff'  => array(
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

        $savedRaw     = $settingsService->getCategorySettings('daysOff');
        $savedDaysOff = is_array($savedRaw) ? $savedRaw : array();

        $mutation = self::buildCompanyDaysOffMutation($savedDaysOff, $input);
        if ($mutation instanceof WP_Error) {
            return $mutation;
        }

        $data = McpApplicationInvoker::invoke(
            UpdateSettingsController::class,
            array('daysOff' => $mutation['daysOff'])
        );
        if ($data instanceof WP_Error) {
            return $data;
        }

        $data            = is_array($data) ? $data : array();
        $updatedSettings = isset($data['settings']) && is_array($data['settings']) ? $data['settings'] : array();
        $persistedRaw    = isset($updatedSettings['daysOff']) && is_array($updatedSettings['daysOff'])
            ? $updatedSettings['daysOff']
            : $mutation['daysOff'];

        return array(
            'action'   => $mutation['pastTenseAction'],
            'dayOffId' => $mutation['dayOffId'],
            'daysOff'  => self::projectCompanyDaysOff($persistedRaw),
        );
    }

    public function checkPermission(): bool
    {
        return McpPermissions::canWriteSettings();
    }

    /**
     * Build updated `settings.daysOff` list from an add/update/remove input.
     *
     * @param array<int, mixed>    $existingDaysOff
     * @param array<string, mixed> $input
     * @return array{daysOff: array<int, array<string, mixed>>, pastTenseAction: string, dayOffId: int}|WP_Error
     */
    public static function buildCompanyDaysOffMutation(array $existingDaysOff, array $input)
    {
        $action = isset($input['action']) && McpDataHelper::toString($input['action']) !== ''
            ? McpDataHelper::toString($input['action'])
            : 'add';

        if (!in_array($action, array('add', 'update', 'remove'), true)) {
            return new WP_Error(
                'amelia_invalid_day_off',
                __('action must be "add", "update", or "remove".', 'ameliabooking'),
                array('status' => 400)
            );
        }

        $normalized = self::normalizeCompanyDaysOffWithIds($existingDaysOff);
        $byId       = array();
        $maxId      = 0;
        foreach ($normalized as $index => $item) {
            $byId[$item['id']] = $index;
            if ($item['id'] > $maxId) {
                $maxId = $item['id'];
            }
        }

        $tz = wp_timezone();

        if ($action === 'remove') {
            $dayOffId = isset($input['dayOffId']) ? McpDataHelper::toInt($input['dayOffId']) : 0;
            if ($dayOffId <= 0 || !isset($byId[$dayOffId])) {
                return new WP_Error(
                    'amelia_not_found',
                    __(
                        'Valid existing dayOffId is required when action is "remove". Use amelia/get-settings to inspect company daysOff IDs.',
                        'ameliabooking'
                    ),
                    array('status' => 404)
                );
            }

            unset($normalized[$byId[$dayOffId]]);

            return array(
                'daysOff'         => self::sortStoredDaysOff(array_values($normalized)),
                'pastTenseAction' => 'removed',
                'dayOffId'        => $dayOffId,
            );
        }

        if ($action === 'update') {
            $dayOffId = isset($input['dayOffId']) ? McpDataHelper::toInt($input['dayOffId']) : 0;
            if ($dayOffId <= 0 || !isset($byId[$dayOffId])) {
                return new WP_Error(
                    'amelia_not_found',
                    __(
                        'Valid existing dayOffId is required when action is "update". Use amelia/get-settings to inspect company daysOff IDs.',
                        'ameliabooking'
                    ),
                    array('status' => 404)
                );
            }

            $current   = $normalized[$byId[$dayOffId]];
            $name      = array_key_exists('name', $input)
                ? sanitize_text_field(trim(McpDataHelper::toString($input['name'])))
                : $current['name'];
            $startDate = array_key_exists('startDate', $input)
                ? sanitize_text_field(trim(McpDataHelper::toString($input['startDate'])))
                : $current['startDate'];
            $endDate   = array_key_exists('endDate', $input)
                ? sanitize_text_field(trim(McpDataHelper::toString($input['endDate'])))
                : $current['endDate'];
            $repeat    = array_key_exists('repeatYearly', $input)
                ? (McpDataHelper::toBool($input['repeatYearly']) ? 1 : 0)
                : $current['repeat'];

            $startDt = McpDataHelper::parseDateTime($startDate, 'Y-m-d', $tz);
            $endDt   = McpDataHelper::parseDateTime($endDate, 'Y-m-d', $tz);
            if ($name === '' || $startDt === null || $endDt === null || $startDt > $endDt) {
                return new WP_Error(
                    'amelia_invalid_day_off',
                    __('Valid name, startDate (YYYY-MM-DD), and endDate >= startDate are required.', 'ameliabooking'),
                    array('status' => 400)
                );
            }

            $normalized[$byId[$dayOffId]] = array(
                'id'        => $dayOffId,
                'name'      => $name,
                'startDate' => $startDate,
                'endDate'   => $endDate,
                'repeat'    => $repeat,
            );

            return array(
                'daysOff'         => self::sortStoredDaysOff(array_values($normalized)),
                'pastTenseAction' => 'updated',
                'dayOffId'        => $dayOffId,
            );
        }

        // action === 'add'
        $name      = isset($input['name']) ? sanitize_text_field(trim(McpDataHelper::toString($input['name']))) : '';
        $startDate = isset($input['startDate'])
            ? sanitize_text_field(trim(McpDataHelper::toString($input['startDate'])))
            : '';
        $endDate   = isset($input['endDate']) && trim(McpDataHelper::toString($input['endDate'])) !== ''
            ? sanitize_text_field(trim(McpDataHelper::toString($input['endDate'])))
            : $startDate;
        $repeat    = isset($input['repeatYearly']) && McpDataHelper::toBool($input['repeatYearly']) ? 1 : 0;

        $startDt = McpDataHelper::parseDateTime($startDate, 'Y-m-d', $tz);
        $endDt   = McpDataHelper::parseDateTime($endDate, 'Y-m-d', $tz);
        if ($name === '' || $startDt === null || $endDt === null || $startDt > $endDt) {
            return new WP_Error(
                'amelia_invalid_day_off',
                __('Valid name, startDate (YYYY-MM-DD), and optional endDate >= startDate are required.', 'ameliabooking'),
                array('status' => 400)
            );
        }

        $newId        = $maxId + 1;
        $normalized[] = array(
            'id'        => $newId,
            'name'      => $name,
            'startDate' => $startDate,
            'endDate'   => $endDate,
            'repeat'    => $repeat,
        );

        return array(
            'daysOff'         => self::sortStoredDaysOff(array_values($normalized)),
            'pastTenseAction' => 'added',
            'dayOffId'        => $newId,
        );
    }

    /**
     * Deterministically assign positive integer IDs to any company daysOff items that were saved with `id: null` in UI.
     *
     * @param mixed $rawDaysOff
     * @return array<int, array{id: int, name: string, startDate: string, endDate: string, repeat: int}>
     */
    public static function normalizeCompanyDaysOffWithIds($rawDaysOff): array
    {
        if (!is_array($rawDaysOff)) {
            return array();
        }

        $seenIds = array();
        $maxId   = 0;

        foreach ($rawDaysOff as $item) {
            if (!is_array($item)) {
                continue;
            }
            $id = isset($item['id']) ? McpDataHelper::toInt($item['id']) : 0;
            if ($id > 0 && !isset($seenIds[$id])) {
                $seenIds[$id] = true;
                if ($id > $maxId) {
                    $maxId = $id;
                }
            }
        }

        $nextId     = $maxId + 1;
        $assigned   = array();
        $normalized = array();

        foreach ($rawDaysOff as $item) {
            if (!is_array($item)) {
                continue;
            }

            $rawId = isset($item['id']) ? McpDataHelper::toInt($item['id']) : 0;
            if ($rawId > 0 && !isset($assigned[$rawId])) {
                $id             = $rawId;
                $assigned[$id] = true;
            } else {
                while (isset($assigned[$nextId]) || isset($seenIds[$nextId])) {
                    $nextId++;
                }
                $id             = $nextId++;
                $assigned[$id] = true;
            }

            $startDate = isset($item['startDate']) ? substr(McpDataHelper::toString($item['startDate']), 0, 10) : '';
            $endDate   = isset($item['endDate']) ? substr(McpDataHelper::toString($item['endDate']), 0, 10) : $startDate;

            $normalized[] = array(
                'id'        => $id,
                'name'      => isset($item['name']) ? McpDataHelper::toString($item['name']) : '',
                'startDate' => $startDate,
                'endDate'   => $endDate !== '' ? $endDate : $startDate,
                'repeat'    => isset($item['repeat']) && McpDataHelper::toBool($item['repeat']) ? 1 : 0,
            );
        }

        return $normalized;
    }

    /**
     * @param mixed $rawDaysOff
     * @return array<int, array<string, mixed>>
     */
    public static function projectCompanyDaysOff($rawDaysOff): array
    {
        $sorted = self::sortStoredDaysOff(self::normalizeCompanyDaysOffWithIds($rawDaysOff));

        return array_map(static function (array $item): array {
            return array(
                'id'           => $item['id'],
                'name'         => $item['name'],
                'startDate'    => $item['startDate'],
                'endDate'      => $item['endDate'],
                'repeatYearly' => $item['repeat'] === 1,
            );
        }, $sorted);
    }

    /**
     * @param array<int, array{id: int, name: string, startDate: string, endDate: string, repeat: int}> $items
     * @return array<int, array{id: int, name: string, startDate: string, endDate: string, repeat: int}>
     */
    private static function sortStoredDaysOff(array $items): array
    {
        usort($items, static function (array $a, array $b): int {
            $cmpStart = strcmp($a['startDate'], $b['startDate']);
            if ($cmpStart !== 0) {
                return $cmpStart;
            }

            $cmpEnd = strcmp($a['endDate'], $b['endDate']);
            if ($cmpEnd !== 0) {
                return $cmpEnd;
            }

            return $a['id'] <=> $b['id'];
        });

        return $items;
    }
}
