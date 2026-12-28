<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Compares decoded JSON values by their content. Databases do not all keep
 * the key order of a stored JSON object (MySQL sorts the keys), so a value
 * read back can differ only in order from the one about to be saved.
 * Objects compare with their keys sorted, at every level; lists keep their
 * order. Anything else compares as it is.
 */
final class CanonicalJson
{
    public static function equals(mixed $a, mixed $b): bool
    {
        return self::normalize($a) === self::normalize($b);
    }

    private static function normalize(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        $value = array_map(self::normalize(...), $value);
        if (! array_is_list($value)) {
            ksort($value, SORT_STRING);
        }

        return $value;
    }
}
