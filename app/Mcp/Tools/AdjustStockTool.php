<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Domains\Approvals\Services\ApprovalService;
use App\Domains\Catalog\Models\Product;
use App\Domains\Catalog\Models\ProductVariant;
use App\Domains\Platform\Exceptions\InvalidStateException;
use App\Domains\Stock\Exceptions\InsufficientStockException;
use App\Domains\Stock\Models\ProductLocation;
use App\Domains\Stock\Models\StockAdjustment;
use App\Domains\Stock\Models\StockAdjustmentRequest;
use App\Mcp\Support\UntrustedText;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[IsDestructive]
class AdjustStockTool extends McpTool
{
    protected string $name = 'adjust_stock';

    protected string $description = 'Adjust the on-hand stock of a product, or of one of its variants, by a positive or negative integer, recording the reason. WARNING: this writes to inventory. Always confirm the product id, the variant and the quantity with the user before invoking. A product sold by variant keeps its stock on the variants: pass product_variant_id for it (get_product lists the variants). Use type "manual" for plain corrections, "count" for cycle-count adjustments, "damage" for write-offs, "return" for customer returns, "transfer" for inter-warehouse moves. When the organization requires approval for this adjustment, nothing changes yet: the result has status "pending_approval" and stock moves once an approver approves it.';

    public function schema(JsonSchema $schema): array
    {
        return [
            'product_id' => $schema->integer()->required()->description('Product id within the caller\'s organization.'),
            'product_variant_id' => $schema->integer()->description('Active variant of that product to adjust. Required when the product is sold by variant (has_variants).'),
            'quantity' => $schema->integer()->required()->description('Signed delta. Positive adds stock, negative removes it.'),
            'type' => $schema->string()->required()->enum(['manual', 'count', 'damage', 'return', 'transfer'])->description('Reason category.'),
            'reason' => $schema->string()->description('Short human label (e.g. "Cycle count Q2", max 255 chars).'),
            'notes' => $schema->string()->description('Free-text notes for the audit log.'),
            'location_id' => $schema->integer()->description('Location bin to apply the delta to. Required when the user is restricted to assigned warehouses.'),
        ];
    }

    public function handle(Request $request): Response
    {
        // Agents copy tool output into write calls; never store the envelope.
        UntrustedText::stripArguments($request);

        $this->authorize(['manage_stock']);

        $validated = $request->validate([
            'product_id' => ['required', 'integer'],
            'product_variant_id' => ['nullable', 'integer'],
            'quantity' => ['required', 'integer', 'not_in:0'],
            'type' => ['required', 'string', 'in:manual,count,damage,return,transfer'],
            'reason' => ['nullable', 'string', 'max:255'],
            'notes' => ['nullable', 'string', 'max:5000'],
            'location_id' => ['nullable', 'integer'],
        ]);

        $product = $this->findInOrganization(Product::class, $validated['product_id'], 'Product');

        // An active variant of this product, in this organization, not
        // deleted: an inactive variant's stock does not count.
        $variant = null;
        if (! empty($validated['product_variant_id'])) {
            $variant = ProductVariant::query()
                ->where('organization_id', $this->organizationId())
                ->where('product_id', $product->id)
                ->where('is_active', true)
                ->find((int) $validated['product_variant_id']);

            if ($variant === null) {
                return Response::error('Variant not found for this product.');
            }
        }

        // A product sold by variant keeps its stock on the variants (checked
        // again by the approval service).
        if ($variant === null && $product->stocksOnVariants()) {
            return Response::error(__(StockAdjustment::VARIANT_REQUIRED_MESSAGE));
        }

        $locationId = isset($validated['location_id']) ? (int) $validated['location_id'] : null;

        if ($locationId !== null && ! ProductLocation::query()->where('organization_id', $this->organizationId())->whereKey($locationId)->exists()) {
            return Response::error('Location not found in this organization.');
        }

        // A restricted user may only adjust a bin in one of their warehouses,
        // for a variant as for the product.
        $this->warehouseAccess()->authorizeLocation($this->user(), $locationId);

        $onHand = (int) ($variant?->stock ?? $product->stock);
        if ($validated['quantity'] < 0 && abs($validated['quantity']) > $onHand) {
            return Response::error("Cannot remove {$validated['quantity']} units; only {$onHand} on hand.");
        }

        $approvals = app(ApprovalService::class);

        try {
            $adjustment = $approvals->submitStockAdjustment(
                user: $this->user(),
                product: $product,
                variant: $variant,
                quantity: (int) $validated['quantity'],
                type: $validated['type'],
                reason: $validated['reason'] ?? null,
                notes: $validated['notes'] ?? null,
                locationId: $locationId,
            );
        } catch (InsufficientStockException|InvalidStateException $e) {
            return Response::error($e->getMessage());
        }

        if ($adjustment instanceof StockAdjustmentRequest) {
            return $this->json([
                'message' => 'This adjustment needs approval. It was sent to an approver; stock has not changed yet.',
                'status' => 'pending_approval',
                'request' => $this->approval($approvals->describe(ApprovalService::STOCK_ADJUSTMENT, $adjustment)),
            ]);
        }

        $product->refresh();

        $payload = [
            'message' => 'Stock adjusted.',
            'adjustment' => [
                'id' => $adjustment->id,
                'type' => $adjustment->type,
                'quantity' => $adjustment->adjustment_quantity ?? $validated['quantity'],
                'reason' => $adjustment->reason,
            ],
            'product' => [
                'id' => $product->id,
                'sku' => $product->sku,
                'name' => $this->untrusted($product->name),
                'stock' => $product->stock,
            ],
        ];

        if ($variant !== null) {
            $variant->refresh();
            $payload['variant'] = [
                'id' => $variant->id,
                'sku' => $variant->sku,
                'title' => $this->untrusted($variant->title),
                'stock' => $variant->stock,
            ];
        }

        return $this->json($payload);
    }
}
