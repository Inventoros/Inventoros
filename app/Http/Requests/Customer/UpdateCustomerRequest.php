<?php

declare(strict_types=1);

namespace App\Http\Requests\Customer;

use App\Http\Requests\Order\StoreOrderRequest;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Validates a customer edit (web surface). Rules unchanged from the previous
 * inline validation in CustomerController::update (name is `sometimes`).
 */
final class UpdateCustomerRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        if (is_string($this->input('currency'))) {
            $this->merge(['currency' => strtoupper(trim($this->input('currency')))]);
        }
    }

    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        $organizationId = $this->user()->organization_id;

        return apply_filters('customer_update_validation_rules', [
            'name' => ['sometimes', 'string', 'max:255'],
            'code' => ['nullable', 'string', 'max:255', Rule::unique('customers', 'code')->where('organization_id', $organizationId)->ignore($this->route('customer'))],
            'company_name' => ['nullable', 'string', 'max:255'],
            'contact_name' => ['nullable', 'string', 'max:255'],
            'email' => ['nullable', 'email', 'max:255'],
            'phone' => ['nullable', 'string', 'max:255'],
            // Address and notes columns are TEXT: 16,000 characters fit its
            // 64 KB on MySQL in any character set (see textRule()).
            'billing_address' => $this->textRule('billing_address', $this->route('customer')?->billing_address),
            'billing_city' => ['nullable', 'string', 'max:255'],
            'billing_state' => ['nullable', 'string', 'max:255'],
            'billing_zip_code' => ['nullable', 'string', 'max:255'],
            'billing_country' => ['nullable', 'string', 'max:255'],
            'shipping_address' => $this->textRule('shipping_address', $this->route('customer')?->shipping_address),
            'shipping_city' => ['nullable', 'string', 'max:255'],
            'shipping_state' => ['nullable', 'string', 'max:255'],
            'shipping_zip_code' => ['nullable', 'string', 'max:255'],
            'shipping_country' => ['nullable', 'string', 'max:255'],
            'tax_id' => ['nullable', 'string', 'max:255'],
            'payment_terms' => ['nullable', 'string', 'max:255'],
            // The column is decimal(12,2).
            'credit_limit' => ['nullable', 'numeric', 'min:0', 'max:9999999999.99'],
            // A currency the order form offers (it preselects the
            // customer's), or the one already saved, left unchanged.
            'currency' => ['nullable', 'string', Rule::in([
                ...StoreOrderRequest::currencyCodes((int) $organizationId),
                ...array_filter([strtoupper(trim((string) $this->route('customer')?->currency))]),
            ])],
            'notes' => $this->textRule('notes', $this->route('customer')?->notes),
            'is_active' => ['nullable', 'boolean'],
        ], $this->route('customer'), $this);
    }

    /**
     * At most 16,000 characters, unless the value is the one already saved:
     * PostgreSQL and SQLite hold longer TEXT, and a longer value written
     * elsewhere can still be saved unchanged.
     *
     * @return array<int, string>
     */
    private function textRule(string $field, ?string $saved): array
    {
        return $saved !== null && $this->input($field) === $saved
            ? ['nullable', 'string']
            : ['nullable', 'string', 'max:16000'];
    }
}
