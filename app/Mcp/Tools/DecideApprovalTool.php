<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Domains\Approvals\Exceptions\ApprovalException;
use App\Domains\Approvals\Services\ApprovalService;
use App\Mcp\Support\UntrustedText;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[IsDestructive]
class DecideApprovalTool extends McpTool
{
    protected string $name = 'decide_approval';

    protected string $description = 'Approve or reject a pending request. WARNING: approving a stock adjustment changes stock; rejecting a transfer cancels it, except a scan station move under review (kind review), which was booked already: approving it acknowledges it and rejecting it moves the goods back with a second transfer; rejecting a sales order cancels it and restocks its goods. Always confirm with the user first. A reason (notes) is required to reject. You cannot decide on your own request unless you are an admin and the organization allows it.';

    public function schema(JsonSchema $schema): array
    {
        return [
            'type' => $schema->string()->required()->enum(ApprovalService::TYPES)->description('What kind of request.'),
            'id' => $schema->integer()->required()->description('Id of the purchase order, stock adjustment request or stock transfer.'),
            'decision' => $schema->string()->required()->enum(['approve', 'reject']),
            'notes' => $schema->string()->description('Comment for the requester. Required when rejecting.'),
        ];
    }

    public function handle(Request $request): Response
    {
        // Agents copy tool output into write calls; never store the envelope.
        UntrustedText::stripArguments($request);

        $validated = $request->validate([
            'type' => ['required', 'string', 'in:'.implode(',', ApprovalService::TYPES)],
            'id' => ['required', 'integer'],
            'decision' => ['required', 'string', 'in:approve,reject'],
            'notes' => ['nullable', 'string', 'max:1000', 'required_if:decision,reject'],
        ]);

        try {
            $this->authorize([ApprovalService::permissionFor($validated['type'])->value]);
        } catch (AuthorizationException) {
            return Response::error('You do not have permission to approve this kind of request.');
        }

        $approvals = app(ApprovalService::class);

        try {
            $subject = $validated['decision'] === 'approve'
                ? $approvals->approve($this->user(), $validated['type'], (int) $validated['id'], $validated['notes'] ?? null)
                : $approvals->reject($this->user(), $validated['type'], (int) $validated['id'], (string) $validated['notes']);
        } catch (ApprovalException $e) {
            return Response::error($e->getMessage());
        }

        $reversal = ApprovalService::reversedBy($subject);
        $message = match (true) {
            // Say so plainly, so the caller does not try to move it back too.
            $reversal !== null => "Rejected and reversed by transfer {$reversal}: its goods are back in the source location.",
            $validated['decision'] !== 'approve' => 'Request rejected.',
            // Say so plainly, so the caller does not try to complete it too.
            ApprovalService::bookedOnApproval($subject) => "Request approved and completed: transfer {$subject->transfer_number} is booked and its stock has moved.",
            ApprovalService::isReview($subject) => "Review acknowledged: transfer {$subject->transfer_number} stays booked.",
            default => 'Request approved.',
        };

        return $this->json([
            'message' => $message,
            'item' => $this->approval($approvals->describe($validated['type'], $subject)),
        ]);
    }
}
