<?php

declare(strict_types=1);

namespace App\GraphQL\Queries;

use App\Domains\Organizations\Support\OrganizationCalendar;
use App\Domains\Stock\Models\StockAdjustment;
use App\Domains\Stock\Services\WarehouseAccessService;
use App\GraphQL\Concerns\RequiresPermissions;
use App\Support\ListSortColumns;
use GraphQL\Type\Definition\ResolveInfo;
use GraphQL\Type\Definition\Type;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\Rule;
use Rebing\GraphQL\Support\Facades\GraphQL;
use Rebing\GraphQL\Support\Query;

class StockAdjustmentsQuery extends Query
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
        'name' => 'stockAdjustments',
        'description' => 'List stock adjustments with optional filters',
    ];

    public function type(): Type
    {
        return Type::listOf(GraphQL::type('StockAdjustment'));
    }

    public function args(): array
    {
        return [
            'product_id' => [
                'type' => Type::int(),
                'description' => 'Filter by product ID',
            ],
            'type' => [
                'type' => Type::string(),
                'description' => 'Filter by adjustment type: manual, count, damage, return, transfer',
            ],
            'date_from' => [
                'type' => Type::string(),
                'description' => 'Filter adjustments from this date (YYYY-MM-DD)',
            ],
            'date_to' => [
                'type' => Type::string(),
                'description' => 'Filter adjustments until this date (YYYY-MM-DD)',
            ],
            'sort_by' => [
                'type' => Type::string(),
                'rules' => ['nullable', 'string', Rule::in(ListSortColumns::STOCK_ADJUSTMENTS)],
                'description' => 'Sort field: '.implode(', ', ListSortColumns::STOCK_ADJUSTMENTS).' (default: created_at)',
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
        if (! auth()->user()?->hasAnyPermission(['manage_stock'])) {
            throw new AuthorizationException('Unauthorized');
        }

        $user = auth()->user();
        $organizationId = $user->organization_id;

        $query = StockAdjustment::with(['product', 'user'])
            ->forOrganization($organizationId);

        app(WarehouseAccessService::class)->scopeByLocation($query, $user, 'stock_adjustments.location_id');

        if (isset($args['product_id'])) {
            $query->forProduct($args['product_id']);
        }

        if (! empty($args['type'])) {
            $query->ofType($args['type']);
        }

        // A date is the organization's day, midnight to midnight in its time
        // zone; a date and time is compared as given.
        if (! empty($args['date_from'])) {
            $query->where('created_at', '>=', OrganizationCalendar::startOfDay($user->organization, $args['date_from']) ?? $args['date_from']);
        }

        if (! empty($args['date_to'])) {
            $query->where('created_at', '<=', OrganizationCalendar::endOfDay($user->organization, $args['date_to']) ?? $args['date_to']);
        }

        $sortBy = $args['sort_by'] ?? 'created_at';
        $sortDir = $args['sort_dir'] ?? 'desc';
        $query->orderBy($sortBy, $sortDir);

        $limit = max(0, min($args['limit'] ?? 50, 100));

        return $query->limit($limit)->get();
    }
}
