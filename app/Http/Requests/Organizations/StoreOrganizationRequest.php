<?php

declare(strict_types=1);

namespace App\Http\Requests\Organizations;

use App\Domains\Currency\Support\Currencies;
use App\Domains\Organizations\Support\OrganizationCreation;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class StoreOrganizationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return OrganizationCreation::allows($this->user());
    }

    public function rules(): array
    {
        $rules = [
            'name' => ['required', 'string', 'max:255'],
            'currency' => ['required', 'string', Rule::in(Currencies::currencyCodes($this->user()->organization?->currency))],
            'timezone' => ['required', 'string', 'timezone:all'],
            'create_warehouse' => ['boolean'],
            'warehouse_name' => [Rule::excludeIf(! $this->boolean('create_warehouse')), 'required', 'string', 'max:255'],
        ];

        $pluginRules = apply_filters('organization_store_validation_rules', [], $this);

        // Plugins may validate fields inside a concrete plugin namespace only.
        return $rules + array_filter($pluginRules, static fn ($key) => is_string($key)
            && preg_match('/^plugins\.[a-zA-Z0-9][a-zA-Z0-9_-]*(?:\.(?:[a-zA-Z0-9_-]+|\*))+$/D', $key), ARRAY_FILTER_USE_KEY);
    }
}
