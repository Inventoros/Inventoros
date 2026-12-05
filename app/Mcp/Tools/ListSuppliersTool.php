<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Domains\Purchasing\Models\Supplier;
use App\Mcp\Support\UntrustedText;
use App\Support\PageSize;
use App\Support\Search;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class ListSuppliersTool extends McpTool
{
    protected string $name = 'list_suppliers';

    protected string $description = 'List suppliers (vendors) for the authenticated organization. Filter by active flag, search by name or code.';

    public function schema(JsonSchema $schema): array
    {
        return [
            'search' => $schema->string()->description('Substring of name or code.'),
            'is_active' => $schema->boolean()->description('Restrict to active or inactive.'),
            'limit' => $schema->integer()->min(1)->max(200)->description('Max results (default 50, max 200).'),
        ];
    }

    public function handle(Request $request): Response
    {
        // Agents copy labelled names into searches.
        UntrustedText::stripArguments($request);

        $this->authorize(['view_suppliers']);

        $request->validate([
            'limit' => ['nullable', 'integer', 'min:1', 'max:200'],
            'search' => ['nullable', 'string', 'max:255'],
            'is_active' => ['nullable', 'boolean'],
        ]);

        $limit = PageSize::resolve($request->get('limit'), 50, 200);

        $suppliers = Supplier::query()
            ->where('organization_id', $this->organizationId())
            ->when($request->get('search'), function ($q, $search) {
                $q->where(function ($q) use ($search) {
                    Search::apply($q, ['name', 'code'], $search);
                });
            })
            ->when($request->get('is_active') !== null, fn ($q) => $q->where('is_active', filter_var($request->get('is_active'), FILTER_VALIDATE_BOOLEAN)))
            ->orderBy('name')
            ->limit($limit)
            ->get(['id', 'name', 'code', 'contact_name', 'email', 'phone', 'currency', 'is_active', 'rating']);

        return $this->json([
            'count' => $suppliers->count(),
            'suppliers' => $suppliers->map(fn (Supplier $s) => UntrustedText::wrapKeys($s->toArray(), ['name', 'contact_name']))->all(),
        ]);
    }
}
