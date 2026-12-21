<?php

namespace AmeliaBooking\Application\Services\TimeSlot;

class SelectedExtrasParser
{
    private const MAX_DECODE_PASSES = 4;

    /**
     * @param mixed $value
     *
     * @return array<int, array{id: int, quantity: int}>|null
     */
    public static function parse($value): ?array
    {
        if (empty($value)) {
            return [];
        }

        if (is_array($value)) {
            return self::normalize($value);
        }

        if (!is_string($value)) {
            return null;
        }

        $value = trim($value);

        if (preg_match('/^\d+-\d+(,\d+-\d+)*$/', $value)) {
            return self::parseIdQuantityList($value);
        }

        for ($pass = 0; $pass < self::MAX_DECODE_PASSES; $pass++) {
            $decoded = json_decode($value, true);

            if (is_array($decoded)) {
                return self::normalize($decoded);
            }

            if ($decoded === null && json_last_error() === JSON_ERROR_NONE) {
                return [];
            }

            $next = is_string($decoded) ? $decoded : stripslashes($value);

            if ($next === $value) {
                return null;
            }

            $value = $next;
        }

        return null;
    }

    /**
     * @return array<int, array{id: int, quantity: int}>
     */
    private static function parseIdQuantityList(string $value): array
    {
        $extras = [];

        foreach (explode(',', $value) as $item) {
            [$id, $quantity] = explode('-', $item);

            $extras[] = ['id' => (int)$id, 'quantity' => (int)$quantity];
        }

        return $extras;
    }

    /**
     * @param array<mixed> $items
     *
     * @return array<int, array{id: int, quantity: int}>|null
     */
    private static function normalize(array $items): ?array
    {
        $extras = [];

        foreach ($items as $item) {
            if (!is_array($item) || !isset($item['id']) || !is_numeric($item['id'])) {
                return null;
            }

            $quantity = $item['quantity'] ?? 0;

            if (!is_numeric($quantity) || $quantity < 0) {
                return null;
            }

            $extras[] = ['id' => (int)$item['id'], 'quantity' => (int)$quantity];
        }

        return $extras;
    }
}
