<?php

declare(strict_types=1);

namespace App\GraphQL\Queries;

use App\Domains\Sales\Models\Order;
use App\Domains\Stock\Services\WarehouseAccessService;
use App\GraphQL\Concerns\RequiresPermissions;
use App\GraphQL\Support\ListResourceLimits;
use GraphQL\Type\Definition\ResolveInfo;
use GraphQL\Type\Definition\Type;
use Illuminate\Auth\Access\AuthorizationException;
use Rebing\GraphQL\Support\Facades\GraphQL;
use Rebing\GraphQL\Support\Query;

class OrderQuery extends Query
{
    use RequiresPermissions;

    /**
     * The REST route's gate; enforced (with the token's abilities) before
     * the resolver runs. See EnforcePermissions.
     */
    protected function permissions(): array
    {
        return ['view_orders'];
    }

    protected $attributes = [
        'name' => 'order',
        'description' => 'Get a single order by ID',
    ];

    public function type(): Type
    {
        return GraphQL::type('Order');
    }

    public function args(): array
    {
        return [
            'id' => [
                'type' => Type::nonNull(Type::int()),
                'description' => 'The ID of the order',
            ],
        ];
    }

    public function resolve($root, array $args, $context, ResolveInfo $resolveInfo)
    {
        // Read authorization: mirror the REST route's permission gate.
        // GraphQL previously enforced none, so any authenticated user could
        // read data their role is denied over REST.
        if (! auth()->user()?->hasPermission('view_orders')) {
            throw new AuthorizationException('Unauthorized');
        }

        $user = auth()->user();
        $organizationId = $user->organization_id;

        $order = Order::with(ListResourceLimits::eager('items.product'))
            ->forOrganization($organizationId)
            ->findOrFail($args['id']);

        // Same warehouse rule as the order changes and the REST endpoint.
        app(WarehouseAccessService::class)->authorizeOrder($user, $order->warehouse_id);

        return $order;
    }
}
