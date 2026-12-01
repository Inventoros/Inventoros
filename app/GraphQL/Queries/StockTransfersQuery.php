<?php

declare(strict_types=1);

namespace App\GraphQL\Queries;

use App\Domains\Stock\Models\StockTransfer;
use App\Domains\Stock\Services\WarehouseAccessService;
use App\GraphQL\Concerns\RequiresPermissions;
use App\GraphQL\Support\ListResourceLimits;
use App\Support\Search;
use GraphQL\Type\Definition\Type;
use Rebing\GraphQL\Support\Facades\GraphQL;
use Rebing\GraphQL\Support\Query;

class StockTransfersQuery extends Query
{
    use RequiresPermissions;

    /** Relations every transfer field may touch, loaded once per query. */
    public const WITH = ['fromLocation', 'toLocation', 'transferredBy', 'items.product', 'items.variant'];

    protected $attributes = [
        'name' => 'stockTransfers',
        'description' => 'List stock transfers with optional filters',
    ];

    protected function permissions(): array
    {
        return ['transfer_stock'];
    }

    public function type(): Type
    {
        return Type::listOf(GraphQL::type('StockTransfer'));
    }

    public function args(): array
    {
        return [
            'status' => ['type' => Type::string(), 'description' => 'pending, in_transit, completed or cancelled'],
            'search' => ['type' => Type::string(), 'description' => 'Search by transfer number'],
            'limit' => ['type' => Type::int(), 'description' => 'Maximum number of results (default: 50, max: 100)'],
        ];
    }

    public function resolve($root, array $args)
    {
        return StockTransfer::with([...self::WITH, ...ListResourceLimits::eager('items')])
            ->forOrganization($this->organizationId())
            ->tap(fn ($q) => app(WarehouseAccessService::class)->scopeByAnyLocation($q, $this->actor(), ['from_location_id', 'to_location_id']))
            ->when($args['status'] ?? null, fn ($query, $status) => $query->byStatus($status))
            ->when($args['search'] ?? null, fn ($query, $search) => Search::apply($query, ['transfer_number'], $search))
            ->latest()
            ->latest('id')
            ->limit(max(1, min($args['limit'] ?? 50, 100)))
            ->get();
    }
}
