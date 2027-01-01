<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Domains\Currency\Support\Currencies;
use App\Domains\Platform\Exceptions\BusinessRuleException;
use App\Domains\Sales\Services\OrderService;
use App\Http\Requests\Order\StoreOrderRequest;
use App\Mcp\Support\McpRecipients;
use App\Mcp\Support\UntrustedText;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[IsDestructive]
class CreateOrderTool extends McpTool
{
    protected string $name = 'create_order';

    protected string $description = 'Create a sales order. WARNING: this decrements stock for every line item; the call fails entirely if any item is short. Always confirm the customer, currency, and item list with the user first.';

    public function schema(JsonSchema $schema): array
    {
        return [
            'customer_name' => $schema->string()->required()->description('Customer or company name.'),
            'customer_email' => $schema->string()->description('Customer email (optional).'),
            'customer_address' => $schema->string()->description('Free-text shipping address.'),
            'currency' => $schema->string()->description('Currency code: one of the configured currencies ('.Currencies::configuredList().') or the organization\'s own; defaults to the organization currency. Lines without unit_price are priced in this currency and fail if the product has no price in it.'),
            'status' => $schema->string()->enum(['pending', 'processing', 'shipped', 'delivered', 'cancelled'])->description('Initial status, default pending.'),
            'order_date' => $schema->string()->description('ISO date, default today.'),
            'notes' => $schema->string()->description('Internal notes.'),
            'items' => $schema->array()->required()->description('Line items: [{product_id, product_variant_id?, quantity, unit_price?, tax_rate?, tax?, discount_type?, discount_value?}]. product_variant_id is required for variant-tracked products. discount_type is percent or fixed. tax_rate is a percent (0-100); the server computes the line tax from it after discounts and ignores tax for that line. Without tax_rate, tax is a line tax amount kept as sent. Must be non-empty.'),
            'discount_type' => $schema->string()->enum(['percent', 'fixed'])->description('Order-level discount type (optional).'),
            'discount_value' => $schema->number()->description('Order-level discount: a percentage (0-100) or an amount, applied after line discounts and before tax.'),
        ];
    }

    public function handle(Request $request): Response
    {
        // Agents copy tool output into write calls; never store the envelope.
        UntrustedText::stripArguments($request);

        $this->authorize(['create_orders']);

        $orgId = $this->organizationId();

        if (is_string($request->get('currency'))) {
            $request->setArguments(['currency' => strtoupper(trim($request->get('currency')))] + $request->all());
        }

        $validated = $request->validate([
            'customer_name' => ['required', 'string', 'max:255'],
            'customer_email' => ['nullable', 'email', 'max:255'],
            'customer_address' => ['nullable', 'string', 'max:5000'],
            // A currency the web order form offers, in capitals.
            'currency' => ['nullable', 'string', Rule::in(StoreOrderRequest::currencyCodes($orgId))],
            'status' => ['nullable', 'string', 'in:pending,processing,shipped,delivered,cancelled'],
            'order_date' => ['nullable', 'date', 'after_or_equal:1970-01-02', 'before:2038-01-19'],
            'notes' => ['nullable', 'string', 'max:5000'],
            'items' => ['required', 'array', 'min:1', 'max:200'],
            'items.*.product_id' => ['required', 'integer', Rule::exists('products', 'id')->where('organization_id', $orgId)->whereNull('deleted_at')],
            'items.*.product_variant_id' => ['nullable', 'integer', Rule::exists('product_variants', 'id')->where('organization_id', $orgId)],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:2147483647'],
            'items.*.unit_price' => ['nullable', 'numeric', 'decimal:0,2', 'min:0', 'max:99999999.99'],
            'items.*.tax' => ['nullable', 'numeric', 'decimal:0,2', 'min:0', 'max:99999999.99'],
            'items.*.tax_rate' => ['nullable', 'numeric', 'decimal:0,3', 'min:0', 'max:100'],
            'items.*.discount_type' => ['nullable', 'string', 'in:percent,fixed'],
            'items.*.discount_value' => ['nullable', 'numeric', 'decimal:0,2', 'min:0', 'max:99999999'],
            'discount_type' => ['nullable', 'string', 'in:percent,fixed'],
            'discount_value' => ['nullable', 'numeric', 'decimal:0,2', 'min:0', 'max:99999999'],
        ]);

        $validated['status'] ??= 'pending';
        // The customer email given here was typed by the agent: never treat
        // it as an address on file when an MCP tool emails this order later.
        $validated['metadata'] = [McpRecipients::CREATED_VIA_KEY => McpRecipients::CREATED_VIA_MCP];
        // No currency: OrderService uses the organization's currency.

        // OrderService owns the create invariant (lock → validate → ledger +
        // decrement, wrapped in SequenceNumberRetry) shared with the
        // web/REST/GraphQL surfaces. A business-rule refusal (stock short of
        // what is available, an invalid line) is reported as a tool error.
        try {
            $order = app(OrderService::class)->create(
                $validated,
                $this->user(),
                // Always "mcp": the source drives staff alerts (an "import"
                // order sends none) and channel reports, so an agent must
                // not pick it.
                'mcp'
            );
        } catch (BusinessRuleException $e) {
            return Response::error($e->getMessage());
        }

        $result = $order->fresh('items');

        return $this->json([
            'message' => 'Order created.',
            'order' => [
                'id' => $result->id,
                'order_number' => $result->order_number,
                'status' => $result->status,
                'currency' => $result->currency,
                'subtotal' => $result->subtotal,
                'discount_amount' => $result->discount_amount,
                'total' => $result->total,
                'item_count' => $result->items->count(),
            ],
        ]);
    }
}
