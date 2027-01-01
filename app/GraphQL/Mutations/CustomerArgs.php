<?php

declare(strict_types=1);

namespace App\GraphQL\Mutations;

use App\Domains\Currency\Support\Currencies;
use App\Domains\Organizations\Models\Organization;
use Closure;
use GraphQL\Type\Definition\Type;
use Illuminate\Validation\Rules\Unique;

/**
 * Customer fields shared by the create and update mutations, with validation
 * mirroring the web and REST customer FormRequests.
 */
final class CustomerArgs
{
    private const STRINGS_255 = [
        'code', 'company_name', 'contact_name', 'phone', 'billing_city', 'billing_state', 'billing_zip_code',
        'billing_country', 'shipping_city', 'shipping_state', 'shipping_zip_code', 'shipping_country',
        'tax_id', 'payment_terms',
    ];

    private const TEXTS = ['billing_address', 'shipping_address', 'notes'];

    /**
     * @return array<string, array<string, mixed>>
     */
    public static function args(bool $requireName): array
    {
        $args = [
            'name' => ['type' => $requireName ? Type::nonNull(Type::string()) : Type::string(), 'description' => 'Customer name'],
            'email' => ['type' => Type::string(), 'description' => 'Email address'],
            'credit_limit' => ['type' => Type::float(), 'description' => 'Credit limit'],
            'currency' => ['type' => Type::string(), 'description' => 'Default currency, any capitals: one of the configured currencies ('.Currencies::configuredList().') or the organization\'s own; on update the customer\'s current one is also accepted'],
            'is_active' => ['type' => Type::boolean(), 'description' => 'Whether the customer is active'],
        ];

        foreach ([...self::STRINGS_255, ...self::TEXTS] as $field) {
            $args[$field] = ['type' => Type::string(), 'description' => ucfirst(str_replace('_', ' ', $field))];
        }

        return $args;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public static function rules(bool $requireName, Unique $uniqueCode, int $organizationId, ?string $currentCurrency = null): array
    {
        $rules = [
            'name' => [$requireName ? 'required' : 'sometimes', 'string', 'max:255'],
            'email' => ['nullable', 'email', 'max:255'],
            // decimal(12, 2), as on the web form and REST.
            'credit_limit' => ['nullable', 'numeric', 'min:0', 'max:9999999999.99'],
            // A currency orders can be placed in (it preselects the order
            // form's), in any capitals; a saved one is kept.
            'currency' => ['nullable', 'string', self::currencyRule($organizationId, $currentCurrency)],
            'is_active' => ['nullable', 'boolean'],
        ];

        foreach (self::STRINGS_255 as $field) {
            $rules[$field] = ['nullable', 'string', 'max:255'];
        }

        foreach (self::TEXTS as $field) {
            // TEXT columns: 16,000 characters fit on MySQL in any character set.
            $rules[$field] = ['nullable', 'string', 'max:16000'];
        }

        $rules['code'][] = $uniqueCode;

        return $rules;
    }

    /** The currency as stored: trimmed and in capitals. */
    public static function normaliseCurrency(mixed $currency): mixed
    {
        return is_string($currency) ? strtoupper(trim($currency)) : $currency;
    }

    private static function currencyRule(int $organizationId, ?string $currentCurrency): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($organizationId, $currentCurrency): void {
            $allowed = [
                ...Currencies::currencyCodes(Organization::currencyFor($organizationId)),
                ...array_filter([self::normaliseCurrency((string) $currentCurrency)]),
            ];

            if (! in_array(self::normaliseCurrency($value), $allowed, true)) {
                $fail('validation.in')->translate();
            }
        };
    }
}
