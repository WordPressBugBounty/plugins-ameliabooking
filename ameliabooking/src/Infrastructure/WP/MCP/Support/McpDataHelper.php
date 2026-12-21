<?php

/**
 * @copyright © Melograno Ventures. All rights reserved.
 * @licence   See LICENCE.md for license details.
 */

declare(strict_types=1);

namespace AmeliaBooking\Infrastructure\WP\MCP\Support;

use DateTimeImmutable;
use DateTimeZone;
use Throwable;
use WP_Error;

class McpDataHelper
{
    public const LIST_DEFAULT_LIMIT = 25;

    public const LIST_MAX_LIMIT = 500;

    public const DEFAULT_DATE_RANGE_DAYS = 90;

    public const MAX_DATE_RANGE_DAYS = 180;

    public const AVAILABILITY_DEFAULT_DAYS = 7;

    public const AVAILABILITY_MAX_DAYS = 14;

    public const MAX_PAYLOAD_BYTES = 819200;

    /**
     * Safely extract a string from mixed input without failing on arrays/objects/booleans.
     *
     * @param mixed  $value
     * @param string $default
     * @return string
     */
    public static function toString($value, string $default = ''): string
    {
        if (is_string($value)) {
            return $value;
        }

        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }

        return $default;
    }

    /**
     * Safely extract a non-empty string or null.
     *
     * @param mixed $value
     * @return string|null
     */
    public static function toNullableString($value): ?string
    {
        $str = self::toString($value, '');

        return $str !== '' ? $str : null;
    }

    /**
     * Safely extract an integer from mixed input.
     *
     * @param mixed $value
     * @param int   $default
     * @return int
     */
    public static function toInt($value, int $default = 0): int
    {
        if (is_int($value)) {
            return $value;
        }

        if (is_float($value) || (is_string($value) && is_numeric(trim($value)))) {
            return (int) $value;
        }

        return $default;
    }

    /**
     * Safely extract a positive integer ID or null.
     *
     * @param mixed $value
     * @return int|null
     */
    public static function toNullableId($value): ?int
    {
        $id = self::toInt($value, 0);

        return $id > 0 ? $id : null;
    }

    /**
     * Safely extract a float from mixed input.
     *
     * @param mixed $value
     * @param float $default
     * @return float
     */
    public static function toFloat($value, float $default = 0.0): float
    {
        if (is_float($value) || is_int($value)) {
            return (float) $value;
        }

        if (is_string($value) && is_numeric(trim($value))) {
            return (float) $value;
        }

        return $default;
    }

    /**
     * Safely extract a strict boolean (handles 'false'/'0' strings properly unlike PHP's (bool) cast).
     *
     * @param mixed $value
     * @param bool  $default
     * @return bool
     */
    public static function toBool($value, bool $default = false): bool
    {
        if (is_bool($value)) {
            return $value;
        }

        if (is_int($value) || is_float($value)) {
            return ((int) $value) !== 0;
        }

        if (is_string($value)) {
            $normalized = strtolower(trim($value));
            if (in_array($normalized, array('1', 'true', 'yes'), true)) {
                return true;
            }
            if (in_array($normalized, array('0', 'false', 'no', ''), true)) {
                return false;
            }
        }

        return $default;
    }

    /**
     * Safely extract a deduplicated list of positive integer IDs from an array (or scalar).
     *
     * @param mixed $value
     * @return array<int, int>
     */
    public static function toPositiveIntList($value): array
    {
        if (!is_array($value)) {
            return array();
        }

        $ids = array();
        foreach ($value as $item) {
            $id = self::toInt($item, 0);
            if ($id > 0) {
                $ids[$id] = $id;
            }
        }

        return array_values($ids);
    }

    /**
     * @param array<string, mixed> $input
     * @return array{page: int, limit: int}
     */
    public static function getListPaginationParams(array $input): array
    {
        $page  = isset($input['page']) ? self::toInt($input['page'], 1) : 1;
        $limit = isset($input['limit']) ? self::toInt($input['limit'], self::LIST_DEFAULT_LIMIT) : self::LIST_DEFAULT_LIMIT;

        return array(
            'page'  => max(1, $page),
            'limit' => min(self::LIST_MAX_LIMIT, max(1, $limit)),
        );
    }

    /**
     * Execute a read callback and enforce JSON encoding and maximum MCP payload size limits.
     *
     * @param callable $callback
     * @return mixed|WP_Error
     */
    public static function runReadCallback(callable $callback)
    {
        try {
            $result = $callback();
            if ($result instanceof WP_Error) {
                return $result;
            }

            $encoded = wp_json_encode($result);
            if ($encoded === false) {
                return new WP_Error('amelia_payload_error', __('Unable to encode MCP response.', 'ameliabooking'));
            }

            if (strlen($encoded) > self::MAX_PAYLOAD_BYTES) {
                return new WP_Error(
                    'amelia_payload_too_large',
                    __('Result is too large for the AI client. Narrow the date range and try again.', 'ameliabooking')
                );
            }

            return $result;
        } catch (Throwable $e) {
            return McpApplicationInvoker::commandFailed($e);
        }
    }

    /**
     * @return array{0: string, 1: string}
     */
    public static function getDefaultDateRange(): array
    {
        return self::clampRange(
            null,
            null,
            self::DEFAULT_DATE_RANGE_DAYS,
            self::MAX_DATE_RANGE_DAYS,
            false
        );
    }

    /**
     * @param string|null $start
     * @param string|null $end
     * @param int         $defaultDays
     * @param int         $maxDays
     * @param bool        $withTime
     * @return array{0: string, 1: string}
     */
    public static function clampRange(
        ?string $start,
        ?string $end,
        int $defaultDays,
        int $maxDays,
        bool $withTime
    ): array {
        $format = $withTime ? 'Y-m-d H:i' : 'Y-m-d';
        $tz     = wp_timezone();
        $now    = (new DateTimeImmutable('now', $tz))->format($format);

        $normalizedStart = self::normalizeDateInput($start, $now, false, $withTime);
        $startDt         = self::parseDateTime($normalizedStart, $format, $tz);
        if ($startDt === null) {
            $normalizedStart = $now;
            $startDt         = new DateTimeImmutable($now, $tz);
        }

        $defaultEndDt  = $startDt->modify('+' . $defaultDays . ' days');
        $defaultEnd    = $defaultEndDt->format($format);
        $normalizedEnd = self::normalizeDateInput($end, $defaultEnd, true, $withTime);
        $endDt         = self::parseDateTime($normalizedEnd, $format, $tz);

        if ($endDt === null || $endDt < $startDt) {
            $normalizedEnd = $defaultEnd;
            $endDt         = $defaultEndDt;
        }

        $maxEndDt = $startDt->modify('+' . $maxDays . ' days');
        if ($endDt > $maxEndDt) {
            $normalizedEnd = $maxEndDt->format($format);
        }

        return array($normalizedStart, $normalizedEnd);
    }

    /**
     * @param string       $value
     * @param string       $format
     * @param DateTimeZone $timezone
     * @return DateTimeImmutable|null
     */
    public static function parseDateTime(string $value, string $format, DateTimeZone $timezone): ?DateTimeImmutable
    {
        $date   = DateTimeImmutable::createFromFormat('!' . $format, $value, $timezone);
        $errors = DateTimeImmutable::getLastErrors();

        if (
            !$date instanceof DateTimeImmutable
            || (is_array($errors) && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))
            || $date->format($format) !== $value
        ) {
            return null;
        }

        return $date;
    }

    /**
     * @param mixed  $value
     * @param string $fallback
     * @param bool   $endOfDay
     * @param bool   $withTime
     * @return string
     */
    public static function normalizeDateInput($value, string $fallback, bool $endOfDay, bool $withTime): string
    {
        if (!is_string($value) || $value === '') {
            return $fallback;
        }

        $value = sanitize_text_field($value);
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return $withTime ? $value . ($endOfDay ? ' 23:59' : ' 00:00') : $value;
        }

        if (preg_match('/^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}/', $value)) {
            return $withTime ? str_replace('T', ' ', substr($value, 0, 16)) : substr($value, 0, 10);
        }

        return $fallback;
    }

    /**
     * @param mixed    $items
     * @param callable $mapper
     * @return array<int, array<string, mixed>>
     */
    public static function mapList($items, callable $mapper): array
    {
        $mapped = array();
        if (!is_array($items)) {
            return $mapped;
        }

        foreach ($items as $item) {
            if (is_array($item)) {
                $mapped[] = $mapper($item);
            }
        }

        return $mapped;
    }

    /**
     * Resolve Amelia's active currency formatting settings with safe defaults.
     *
     * @return array{code: string, symbol: string, position: string, decimals: int, separator: int}
     */
    public static function getCurrencyConfig(): array
    {
        $defaults = array(
            'code'      => 'USD',
            'symbol'    => '$',
            'position'  => 'before',
            'decimals'  => 2,
            'separator' => 1,
        );

        try {
            $container = McpApplicationInvoker::peekContainer();
            if ($container === null || !$container->has('domain.settings.service')) {
                return $defaults;
            }

            $settingsService = $container->get('domain.settings.service');
            if (!is_object($settingsService) || !method_exists($settingsService, 'getCategorySettings')) {
                return $defaults;
            }

            $payments = $settingsService->getCategorySettings('payments');
            if (!is_array($payments)) {
                return $defaults;
            }

            return array(
                'code'      => isset($payments['currency']) && self::toString($payments['currency']) !== ''
                    ? self::toString($payments['currency'], 'USD')
                    : 'USD',
                'symbol'    => isset($payments['symbol']) && self::toString($payments['symbol']) !== ''
                    ? self::toString($payments['symbol'], '$')
                    : '$',
                'position'  => isset($payments['priceSymbolPosition']) && self::toString($payments['priceSymbolPosition']) !== ''
                    ? self::toString($payments['priceSymbolPosition'], 'before')
                    : 'before',
                'decimals'  => isset($payments['priceNumberOfDecimals'])
                    ? max(0, min(4, self::toInt($payments['priceNumberOfDecimals'], 2)))
                    : 2,
                'separator' => isset($payments['priceSeparator'])
                    ? max(1, min(4, self::toInt($payments['priceSeparator'], 1)))
                    : 1,
            );
        } catch (Throwable $e) {
            return $defaults;
        }
    }
}
