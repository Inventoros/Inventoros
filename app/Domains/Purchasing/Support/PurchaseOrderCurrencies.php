<?php

declare(strict_types=1);

namespace App\Domains\Purchasing\Support;

use App\Domains\Currency\Support\Currencies;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Purchasing\Models\Supplier;
use Closure;

/**
 * The currencies a purchase order may be raised in over the API, GraphQL and
 * MCP: a configured one, the organization's or the supplier's own (which may
 * be any code, such as one entered before the organization changed its
 * currency). Codes are three capital letters; callers store them upper-cased.
 */
final class PurchaseOrderCurrencies
{
    /**
     * @param  list<string|null>  $extra  Further codes to allow, such as the purchase order's own
     * @return list<string>
     */
    public static function codes(int $organizationId, mixed $supplierId, array $extra = []): array
    {
        $supplierCurrency = is_numeric($supplierId)
            ? Supplier::withoutGlobalScopes()->whereKey((int) $supplierId)->where('organization_id', $organizationId)->value('currency')
            : null;

        return array_values(array_unique(array_filter(
            [
                ...Currencies::currencyCodes(Organization::currencyFor($organizationId)),
                ...array_map(fn ($code) => self::normalise($code), [$supplierCurrency, ...$extra]),
            ],
            fn ($code) => is_string($code) && $code !== '',
        )));
    }

    /** The code as stored: trimmed and in capitals. */
    public static function normalise(mixed $code): mixed
    {
        return is_string($code) ? strtoupper(trim($code)) : $code;
    }

    /**
     * A validation rule accepting any capitals, for surfaces that cannot
     * normalise the input before validating it.
     *
     * @param  list<string|null>  $extra
     */
    public static function rule(int $organizationId, mixed $supplierId, array $extra = []): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($organizationId, $supplierId, $extra): void {
            $code = self::normalise($value);

            if (! is_string($code) || preg_match('/^[A-Z]{3}\z/', $code) !== 1) {
                $fail('validation.regex')->translate();

                return;
            }

            if (! in_array($code, self::codes($organizationId, $supplierId, $extra), true)) {
                $fail('validation.in')->translate();
            }
        };
    }
}
