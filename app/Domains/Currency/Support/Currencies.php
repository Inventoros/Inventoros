<?php

declare(strict_types=1);

namespace App\Domains\Currency\Support;

final class Currencies
{
    /**
     * Include the organization's existing code for installations using a legacy currency.
     *
     * @return array<int, string>
     */
    public static function currencyCodes(?string $current): array
    {
        $codes = array_keys((array) config('currencies.supported', []));
        $current = strtoupper(trim((string) $current));

        if ($current !== '' && ! in_array($current, $codes, true)) {
            $codes[] = $current;
        }

        return $codes;
    }
}
