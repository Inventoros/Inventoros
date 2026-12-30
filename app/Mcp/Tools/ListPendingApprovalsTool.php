<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Domains\Approvals\Services\ApprovalService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class ListPendingApprovalsTool extends McpTool
{
    protected string $name = 'list_pending_approvals';

    /** The oldest requests first, at most this many. */
    private const LIMIT = 100;

    protected string $description = 'List the purchase orders, stock adjustment requests, stock transfers and sales orders waiting for the caller\'s approval. Each item has a type (purchase_order, stock_adjustment, stock_transfer, sales_order) and id to pass to decide_approval, and a kind: approval (decided before it goes ahead) or review (a scan station move already booked; approving acknowledges it, rejecting moves the goods back). Requests the caller raised themselves are left out unless they may approve their own.';

    public function schema(JsonSchema $schema): array
    {
        return [];
    }

    public function handle(Request $request): Response
    {
        // Bounded like the GraphQL view: a large backlog must not hydrate and
        // authorize every pending row on each call.
        $items = app(ApprovalService::class)->pendingFor($this->user(), self::LIMIT);

        // The summaries and notes repeat what requesters, customers and
        // suppliers typed, and the reader is the person meant to check it:
        // label them so planted text cannot pass for an instruction.
        return $this->json([
            'count' => $items->count(),
            'limited' => $items->count() >= self::LIMIT,
            'items' => $items->map($this->approval(...))->all(),
        ]);
    }
}
