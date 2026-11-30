<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Mcp\Concerns\AuthenticatesMcpRequest;
use App\Mcp\Support\UntrustedText;
use App\Support\PageSize;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;

/**
 * Base class for every core Inventoros MCP tool.
 *
 * It keeps the rules each tool must follow in one place, so a new tool gets
 * them by default:
 *
 * - authentication, organization scope, permission + token-ability checks
 *   and warehouse access (AuthenticatesMcpRequest);
 * - records looked up by id only inside the token's organization, with the
 *   same "not found" answer whether the id is unknown or another
 *   organization's (findInOrganization);
 * - list arguments validated before they reach a query, page sizes capped
 *   (listRules, paginate);
 * - responses that carry people-entered text announce it (json, paginated).
 */
abstract class McpTool extends Tool
{
    use AuthenticatesMcpRequest;

    protected const DEFAULT_PAGE_SIZE = 15;

    protected const MAX_PAGE_SIZE = 100;

    /**
     * JSON Schema for the shared `page` and `per_page` arguments.
     *
     * @return array<string, mixed>
     */
    protected function paginationSchema(JsonSchema $schema, int $default = self::DEFAULT_PAGE_SIZE): array
    {
        return [
            'page' => $schema->integer()->min(1)->description('1-indexed page number.'),
            'per_page' => $schema->integer()->min(1)->max(self::MAX_PAGE_SIZE)->description("Items per page (default {$default}, max ".self::MAX_PAGE_SIZE.').'),
        ];
    }

    /**
     * Validation rules for list arguments. The JSON Schema is advisory (the
     * server does not enforce it), so an array `search` or a "false" string
     * flag must be refused here, not reach the query. `page` and `per_page`
     * stay lenient: PageSize clamps them.
     *
     * @param  array<int, string>  $sortColumns
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    protected function listRules(array $sortColumns = [], array $extra = []): array
    {
        $rules = [
            // A bare number is a fine search term (an order or PO number).
            'search' => ['nullable', function (string $attribute, mixed $value, \Closure $fail): void {
                if (! is_string($value) && ! is_int($value) && ! is_float($value)) {
                    $fail('The search must be text.');
                }
            }, 'max:255'],
        ];

        if ($sortColumns !== []) {
            $rules['sort_by'] = ['nullable', 'string', Rule::in($sortColumns)];
            $rules['sort_dir'] = ['nullable', 'string', Rule::in(['asc', 'desc'])];
        }

        return $rules + $extra;
    }

    /**
     * Order a query by an allow-listed `sort_by` / `sort_dir` (desc default).
     *
     * @param  array<int, string>  $allowed
     */
    protected function sort(Builder $query, Request $request, array $allowed, string $default = 'created_at'): Builder
    {
        $sortBy = in_array($request->get('sort_by'), $allowed, true) ? $request->get('sort_by') : $default;
        $sortDir = $request->get('sort_dir') === 'asc' ? 'asc' : 'desc';

        return $query->orderBy($sortBy, $sortDir);
    }

    protected function paginate(Builder $query, Request $request, int $default = self::DEFAULT_PAGE_SIZE): LengthAwarePaginator
    {
        $perPage = PageSize::resolve($request->get('per_page'), $default, self::MAX_PAGE_SIZE);
        $page = max((int) ($request->get('page') ?? 1), 1);

        return $query->paginate(perPage: $perPage, page: $page);
    }

    /**
     * A page of rows plus its pagination block.
     *
     * @param  callable(mixed): array<string, mixed>  $row
     * @param  array<string, mixed>  $extra
     */
    protected function paginated(LengthAwarePaginator $paginator, callable $row, array $extra = []): Response
    {
        return $this->json([
            'data' => collect($paginator->items())->map($row)->values()->all(),
            'pagination' => [
                'page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
            ],
        ] + $extra);
    }

    /**
     * A JSON response. When any value carries the untrusted-data envelope
     * the notice is added, so no tool can return labelled text without it.
     *
     * @param  array<string, mixed>  $payload
     */
    protected function json(array $payload): Response
    {
        return Response::json(UntrustedText::withNotice($payload));
    }

    /**
     * Find a record by id inside the token's organization, or answer
     * "<label> not found in this organization." An id that belongs to
     * another organization gets the same answer as one that does not exist.
     *
     * @template TModel of Model
     *
     * @param  class-string<TModel>|Builder<TModel>  $query
     * @return TModel
     */
    protected function findInOrganization(string|Builder $query, mixed $id, string $label): Model
    {
        $builder = is_string($query) ? $query::query() : $query;
        $record = is_numeric($id) && (int) $id > 0
            ? $builder->where($builder->getModel()->qualifyColumn('organization_id'), $this->organizationId())->find((int) $id)
            : null;

        if (! $record instanceof Model) {
            throw ValidationException::withMessages(['id' => "{$label} not found in this organization."]);
        }

        return $record;
    }

    /**
     * An ApprovalService::describe() row with its people-entered text wrapped.
     *
     * @param  array<string, mixed>  $item
     * @return array<string, mixed>
     */
    protected function approval(array $item): array
    {
        return UntrustedText::wrapKeys($item, ['title', 'summary', 'requester', 'approver', 'notes']);
    }

    /**
     * Wrap people-entered text for the agent (see UntrustedText).
     */
    protected function untrusted(?string $text): ?string
    {
        return UntrustedText::wrap($text);
    }
}
