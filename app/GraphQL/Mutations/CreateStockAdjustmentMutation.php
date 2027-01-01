<?php

declare(strict_types=1);

namespace App\GraphQL\Mutations;

use App\Domains\Approvals\Services\ApprovalService;
use App\Domains\Catalog\Models\Product;
use App\Domains\Catalog\Models\ProductVariant;
use App\Domains\Platform\Exceptions\InvalidStateException;
use App\Domains\Stock\Exceptions\InsufficientStockException;
use App\Domains\Stock\Models\ProductLocation;
use App\Domains\Stock\Models\StockAdjustment;
use App\Domains\Stock\Services\WarehouseAccessService;
use App\GraphQL\Concerns\RequiresPermissions;
use App\GraphQL\Support\OrganizationExists;
use GraphQL\Error\Error;
use GraphQL\Type\Definition\ResolveInfo;
use GraphQL\Type\Definition\Type;
use Rebing\GraphQL\Support\Facades\GraphQL;
use Rebing\GraphQL\Support\Mutation;

class CreateStockAdjustmentMutation extends Mutation
{
    use RequiresPermissions;

    /**
     * The REST route's gate; enforced (with the token's abilities) before
     * the resolver runs. See EnforcePermissions.
     */
    protected function permissions(): array
    {
        return ['manage_stock'];
    }

    protected $attributes = [
        'name' => 'createStockAdjustment',
        'description' => 'Create a stock adjustment for a product, or for one of its variants',
    ];

    public function type(): Type
    {
        return GraphQL::type('StockAdjustment');
    }

    public function args(): array
    {
        return [
            'product_id' => [
                'type' => Type::nonNull(Type::int()),
                'description' => 'The product ID to adjust',
                'rules' => ['required', 'integer', OrganizationExists::rule('products')->whereNull('deleted_at')],
            ],
            'product_variant_id' => [
                'type' => Type::int(),
                'description' => 'The active variant of that product to adjust. Required when the product is sold by variant (has_variants).',
                'rules' => ['nullable', 'integer'],
            ],
            'quantity' => [
                'type' => Type::nonNull(Type::int()),
                'description' => 'Adjustment quantity (positive or negative, not zero)',
                'rules' => ['required', 'integer', 'not_in:0'],
            ],
            'type' => [
                'type' => Type::nonNull(Type::string()),
                'description' => 'Adjustment type: manual, count, damage, return, transfer',
                'rules' => ['required', 'string', 'in:manual,count,damage,return,transfer'],
            ],
            'reason' => [
                'type' => Type::string(),
                'description' => 'Reason for adjustment',
                'rules' => ['nullable', 'string', 'max:255'],
            ],
            'notes' => [
                'type' => Type::string(),
                'description' => 'Additional notes',
                'rules' => ['nullable', 'string', 'max:5000'],
            ],
            'location_id' => [
                'type' => Type::int(),
                'description' => 'Location bin to apply the adjustment to. Required for users restricted to assigned warehouses.',
                'rules' => ['nullable', 'integer'],
            ],
        ];
    }

    public function resolve($root, array $args, $context, ResolveInfo $resolveInfo)
    {
        $user = auth()->user();
        if (!$user->hasPermission('manage_stock')) {
            throw new \Illuminate\Auth\Access\AuthorizationException('Unauthorized');
        }

        $organizationId = $user->organization_id;

        $product = Product::where('id', $args['product_id'])
            ->where('organization_id', $organizationId)
            ->first();

        if (!$product) {
            throw new Error('Product not found');
        }

        // An active variant of this product, in this organization, not
        // deleted: an inactive variant's stock does not count.
        $variant = null;
        if (! empty($args['product_variant_id'])) {
            $variant = ProductVariant::where('organization_id', $organizationId)
                ->where('product_id', $product->id)
                ->where('is_active', true)
                ->find($args['product_variant_id'])
                ?? throw new Error('Variant not found');
        }

        $locationId = $args['location_id'] ?? null;

        if ($locationId !== null && ! ProductLocation::where('id', $locationId)->where('organization_id', $organizationId)->exists()) {
            throw new Error('Location not found');
        }

        // A restricted user may only adjust a bin in one of their warehouses,
        // for a variant as for the product.
        app(WarehouseAccessService::class)->authorizeLocation($user, $locationId);

        // An adjustment the organization's approval rules cover cannot be
        // applied directly; it has to go through an approver.
        if (app(ApprovalService::class)->stockAdjustmentNeedsApproval($product, $variant, (int) $args['quantity'])) {
            throw new Error('This adjustment needs approval. Submit it with requestStockAdjustmentApproval.');
        }

        // Like the web, REST and MCP adjustments: never below zero, and never
        // into units stock reservations promise unless the type records a
        // physical correction (recount, damage, loss). A product sold by
        // variant keeps its stock on the variants.
        try {
            if ($variant !== null) {
                $adjustment = StockAdjustment::adjustVariant(
                    $variant,
                    $args['quantity'],
                    $args['type'],
                    $args['reason'] ?? null,
                    $args['notes'] ?? null,
                    allowNegative: false,
                    locationId: $locationId,
                );
            } else {
                StockAdjustment::assertProductLevelAdjustable($product);

                $adjustment = StockAdjustment::adjust(
                    $product,
                    $args['quantity'],
                    $args['type'],
                    $args['reason'] ?? null,
                    $args['notes'] ?? null,
                    allowNegative: false,
                    locationId: $locationId,
                );
            }
        } catch (InsufficientStockException|InvalidStateException $e) {
            throw new Error($e->getMessage());
        }

        $adjustment->load(['product', 'user']);

        return $adjustment;
    }
}
