<?php

declare(strict_types=1);

namespace App\GraphQL\Queries;

use App\Domains\Sales\Models\Order;
use App\Domains\Stock\Services\WarehouseAccessService;
use App\GraphQL\Concerns\RequiresPermissions;
use App\GraphQL\Support\ListResourceLimits;
use App\Support\ListSortColumns;
use App\Support\Search;
use GraphQL\Type\Definition\ResolveInfo;
use GraphQL\Type\Definition\Type;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\Rule;
use Rebing\GraphQL\Support\Facades\GraphQL;
use Rebing\GraphQL\Support\Query;

class OrdersQuery extends Query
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
        'name' => 'orders',
        'description' => 'List orders with optional filters',
    ];

    public function type(): Type
    {
        return Type::listOf(GraphQL::type('Order'));
    }

    public function args(): array
    {
        return [
            'search' => [
                'type' => Type::string(),
                'description' => 'Search by order number, customer name, or email',
            ],
            'status' => [
                'type' => Type::string(),
                'description' => 'Filter by status: pending, processing, shipped, delivered, cancelled',
            ],
            'source' => [
                'type' => Type::string(),
                'description' => 'Filter by order source',
            ],
            'date_from' => [
                'type' => Type::string(),
                'description' => 'Filter orders from this date (YYYY-MM-DD)',
            ],
            'date_to' => [
                'type' => Type::string(),
                'description' => 'Filter orders until this date (YYYY-MM-DD)',
            ],
            'sort_by' => [
                'type' => Type::string(),
                'rules' => ['nullable', 'string', Rule::in(ListSortColumns::ORDERS)],
                'description' => 'Sort field: '.implode(', ', ListSortColumns::ORDERS).' (default: created_at)',
            ],
            'sort_dir' => [
                'type' => Type::string(),
                'rules' => ['nullable', 'string', ListSortColumns::DIRECTION_RULE],
                'description' => 'Sort direction: asc or desc, in any case (default: desc)',
            ],
            'limit' => [
                'type' => Type::int(),
                'description' => 'Maximum number of results (default: 50, max: 100)',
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

        $query = Order::with(ListResourceLimits::eager('items'))
            ->forOrganization($organizationId)
            ->tap(fn ($query) => app(WarehouseAccessService::class)->scopeOrders($query, $user));

        if (! empty($args['search'])) {
            $search = $args['search'];
            $query->where(function ($q) use ($search) {
                Search::apply($q, ['order_number', 'customer_name', 'customer_email', 'external_id', 'external_reference', 'metadata->channel_order_number', 'metadata->shopify->name'], $search);
            });
        }

        if (! empty($args['status'])) {
            $query->byStatus($args['status']);
        }

        if (! empty($args['source'])) {
            $query->bySource($args['source']);
        }

        if (! empty($args['date_from'])) {
            $query->where('order_date', '>=', $args['date_from']);
        }

        if (! empty($args['date_to'])) {
            $query->where('order_date', '<=', $args['date_to']);
        }

        $sortBy = $args['sort_by'] ?? 'created_at';
        $sortDir = $args['sort_dir'] ?? 'desc';
        $query->orderBy($sortBy, $sortDir);

        $limit = max(0, min($args['limit'] ?? 50, 100));

        return $query->limit($limit)->get();
    }
}
