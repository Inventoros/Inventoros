<?php

declare(strict_types=1);

namespace App\GraphQL\Queries;

use App\Domains\Sales\Models\Customer;
use App\Domains\Stock\Services\WarehouseAccessService;
use App\GraphQL\Concerns\RequiresPermissions;
use GraphQL\Error\Error;
use GraphQL\Type\Definition\Type;
use Rebing\GraphQL\Support\Facades\GraphQL;
use Rebing\GraphQL\Support\Query;

class CustomerQuery extends Query
{
    use RequiresPermissions;

    protected $attributes = [
        'name' => 'customer',
        'description' => 'Get a single customer by ID',
    ];

    protected function permissions(): array
    {
        return ['view_customers'];
    }

    public function type(): Type
    {
        return GraphQL::type('Customer');
    }

    public function args(): array
    {
        return [
            'id' => ['type' => Type::nonNull(Type::int()), 'description' => 'The ID of the customer'],
        ];
    }

    public function resolve($root, array $args)
    {
        // Counts the orders the caller may see: those of their warehouses
        // and those with none, as the orders query lists them.
        $user = auth()->user();

        return Customer::withCount(['orders' => fn ($orders) => app(WarehouseAccessService::class)->scopeOrders($orders, $user)])
            ->forOrganization($this->organizationId())
            ->find($args['id']) ?? throw new Error('Customer not found');
    }
}
