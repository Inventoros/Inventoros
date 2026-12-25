<?php

declare(strict_types=1);

namespace App\GraphQL\Mutations;

use App\Domains\Approvals\Services\ApprovalService;
use App\Domains\Catalog\Models\Product;
use App\Domains\Catalog\Models\ProductVariant;
use App\Domains\Platform\Exceptions\InvalidStateException;
use App\Domains\Stock\Exceptions\InsufficientStockException;
use App\Domains\Stock\Models\ProductLocation;
use App\Domains\Stock\Services\WarehouseAccessService;
use App\GraphQL\Concerns\RequiresPermissions;
use GraphQL\Error\Error;
use GraphQL\Type\Definition\ResolveInfo;
use GraphQL\Type\Definition\Type;
use Rebing\GraphQL\Support\Facades\GraphQL;
use Rebing\GraphQL\Support\Mutation;

/**
 * Hold a stock adjustment for approval. Stock does not change until an
 * approver approves it (decideApproval).
 */
class RequestStockAdjustmentApprovalMutation extends Mutation
{
    use RequiresPermissions;

    protected $attributes = [
        'name' => 'requestStockAdjustmentApproval',
        'description' => 'Submit a stock adjustment for approval; stock changes only once it is approved',
    ];

    protected function permissions(): array
    {
        return ['manage_stock'];
    }

    public function type(): Type
    {
        return GraphQL::type('ApprovalItem');
    }

    public function args(): array
    {
        return [
            'product_id' => ['type' => Type::nonNull(Type::int()), 'rules' => ['required', 'integer']],
            'product_variant_id' => ['type' => Type::int(), 'rules' => ['nullable', 'integer']],
            'quantity' => ['type' => Type::nonNull(Type::int()), 'description' => 'Signed change', 'rules' => ['required', 'integer', 'not_in:0']],
            'type' => [
                'type' => Type::nonNull(Type::string()),
                'description' => 'Adjustment type: manual, count, damage, return, transfer',
                'rules' => ['required', 'string', 'in:manual,count,damage,return,transfer'],
            ],
            'reason' => ['type' => Type::string(), 'rules' => ['nullable', 'string', 'max:255']],
            'notes' => ['type' => Type::string(), 'rules' => ['nullable', 'string', 'max:5000']],
            'location_id' => [
                'type' => Type::int(),
                'description' => 'Location bin the adjustment applies to once approved. Required for users restricted to assigned warehouses.',
                'rules' => ['nullable', 'integer'],
            ],
        ];
    }

    public function resolve($root, array $args, $context, ResolveInfo $resolveInfo)
    {
        // Role and token ability are both enforced by RequiresPermissions.
        $user = $this->actor();

        $product = Product::where('organization_id', $user->organization_id)->find($args['product_id'])
            ?? throw new Error('Product not found');

        $variant = null;
        if (! empty($args['product_variant_id'])) {
            $variant = ProductVariant::where('product_id', $product->id)->find($args['product_variant_id'])
                ?? throw new Error('Variant not found');
        }

        $locationId = $args['location_id'] ?? null;

        if ($locationId !== null && ! ProductLocation::where('id', $locationId)->where('organization_id', $user->organization_id)->exists()) {
            throw new Error('Location not found');
        }

        // A restricted user may only adjust a bin in one of their warehouses.
        app(WarehouseAccessService::class)->authorizeLocation($user, $locationId);

        $approvals = app(ApprovalService::class);

        try {
            $request = $approvals->requestStockAdjustment(
                $user, $product, $variant, (int) $args['quantity'], $args['type'], $args['reason'] ?? null, $args['notes'] ?? null, $locationId,
            );
        } catch (InsufficientStockException|InvalidStateException $e) {
            throw new Error($e->getMessage());
        }

        return $approvals->describe(ApprovalService::STOCK_ADJUSTMENT, $request->load(['product', 'variant', 'requester']));
    }
}
