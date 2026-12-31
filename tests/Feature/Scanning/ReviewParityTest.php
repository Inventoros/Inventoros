<?php

declare(strict_types=1);

namespace Tests\Feature\Scanning;

use App\Domains\Approvals\Services\ApprovalService;
use App\Domains\Notifications\Models\Notification;
use App\Domains\Organizations\Models\User;
use App\Domains\Stock\Models\StockTransfer;
use App\Domains\Stock\Services\ProductLocationStockService;
use App\Domains\Stock\Services\StockTransferService;
use App\Mail\ApprovalEmail;
use App\Mcp\Servers\InventorosServer;
use App\Mcp\Tools\DecideApprovalTool;
use App\Mcp\Tools\ListPendingApprovalsTool;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Scanning\Concerns\StationWorld;
use Tests\TestCase;

/**
 * A reviewed station move reads the same on every surface: the web pages,
 * REST, GraphQL, MCP, notifications, emails and plugin hooks all carry
 * `kind` (approval or review) and `reversal_transfer`, and word a decision
 * as "Review acknowledged" or "Rejected and reversed by transfer X".
 */
final class ReviewParityTest extends TestCase
{
    use RefreshDatabase;
    use StationWorld;

    private User $approver;

    private User $mover;

    private StockTransfer $transfer;

    /** @var array<int, array<int, mixed>> */
    private array $requested = [];

    /** @var array<int, array<int, mixed>> */
    private array $decided = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWorld();
        $this->approvals(['stock_transfers_enabled' => true, 'stock_transfers_mode' => 'review_after']);
        $this->approver = $this->worker(['view_products', 'transfer_stock', 'approve_stock_transfers']);

        add_action('approval_requested', function (...$args): void {
            $this->requested[] = $args;
        });
        add_action('approval_decided', function (...$args): void {
            $this->decided[] = $args;
        });

        $this->mover = $this->workerFor('move');
        $session = $this->sessionId($this->mover, 'move');
        $this->scan($this->mover, $session, [
            'product_id' => $this->bolt->id, 'location_id' => $this->binA->id, 'to_location_id' => $this->binB->id, 'quantity' => 3,
        ])->assertOk()->assertJsonPath('scan.outcome', 'applied');
        $this->transfer = StockTransfer::sole();
    }

    public function test_the_description_says_it_is_a_review(): void
    {
        $item = app(ApprovalService::class)->describe(ApprovalService::STOCK_TRANSFER, $this->transfer->fresh());

        $this->assertSame('review', $item['kind']);
        $this->assertNull($item['reversal_transfer']);
        $this->assertFalse($item['complete_on_approval'], 'approving a review books nothing');
        $this->assertSame('completed', $item['transfer_status']);
        $this->assertSame('pending', $item['status']);

        // An ordinary held transfer, and every other type, is an approval.
        $this->approvals(['stock_transfers_enabled' => true]);
        $held = app(StockTransferService::class)->create($this->organization->id, $this->mover, [
            'from_location_id' => $this->binA->id, 'to_location_id' => $this->binB->id,
            'items' => [['product_id' => $this->bolt->id, 'quantity' => 1]],
        ]);
        $plain = app(ApprovalService::class)->describe(ApprovalService::STOCK_TRANSFER, $held->fresh());
        $this->assertSame('approval', $plain['kind']);
        $this->assertNull($plain['reversal_transfer']);
    }

    public function test_the_web_queue_and_decisions_word_a_review(): void
    {
        $this->actingAs($this->approver)->get(route('approvals.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('pending.0.id', $this->transfer->id)
                ->where('pending.0.kind', 'review')
                ->where('pending.0.reversal_transfer', null)
                ->where('pending.0.complete_on_approval', false));

        $this->actingAs($this->approver)
            ->post(route('approvals.reject', ['type' => 'stock_transfer', 'id' => $this->transfer->id]), ['notes' => 'Wrong bin'])
            ->assertSessionHas('success', 'Rejected and reversed by transfer '.$this->reversal()->transfer_number.'.');

        $this->actingAs($this->approver)->get(route('stock-transfers.show', $this->transfer->id))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('transfer.approval_kind', 'review')
                ->where('transfer.approval_status', 'rejected')
                ->where('transfer.reversal_transfer.transfer_number', $this->reversal()->transfer_number));

        // And the reversal's page links back to the move it reversed.
        $this->actingAs($this->approver)->get(route('stock-transfers.show', $this->reversal()->id))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('transfer.reversal_transfer', null)
                ->where('transfer.reversed_transfer.id', $this->transfer->id)
                ->where('transfer.reversed_transfer.transfer_number', $this->transfer->transfer_number));
        $this->actingAs($this->approver)->get(route('stock-transfers.show', $this->transfer->id))
            ->assertInertia(fn (Assert $page) => $page->where('transfer.reversed_transfer', null));
    }

    public function test_the_web_flash_says_a_review_was_acknowledged(): void
    {
        $this->actingAs($this->approver)
            ->post(route('approvals.approve', ['type' => 'stock_transfer', 'id' => $this->transfer->id]))
            ->assertSessionHas('success', 'Review acknowledged.');
    }

    public function test_the_rest_api_lists_and_decides_a_review(): void
    {
        $token = $this->approver->createToken('approvals', ['*'])->plainTextToken;
        $this->app['auth']->forgetGuards();

        $this->withToken($token)->getJson('/api/v1/approvals')->assertOk()
            ->assertJsonPath('data.0.id', $this->transfer->id)
            ->assertJsonPath('data.0.kind', 'review')
            ->assertJsonPath('data.0.reversal_transfer', null)
            ->assertJsonPath('data.0.complete_on_approval', false);

        $this->withToken($token)->postJson("/api/v1/approvals/stock_transfer/{$this->transfer->id}/reject", ['notes' => 'Wrong bin'])
            ->assertOk()
            ->assertJsonPath('message', 'Rejected and reversed by transfer '.$this->reversal()->transfer_number)
            ->assertJsonPath('data.status', 'rejected')
            ->assertJsonPath('data.kind', 'review')
            ->assertJsonPath('data.reversal_transfer', $this->reversal()->transfer_number)
            ->assertJsonPath('data.transfer_status', 'completed');

        // The requester sees the outcome among their own requests.
        $mine = $this->mover->createToken('mine', ['*'])->plainTextToken;
        $this->app['auth']->forgetGuards();
        $this->withToken($mine)->getJson('/api/v1/approvals/mine')->assertOk()
            ->assertJsonPath('data.0.kind', 'review')
            ->assertJsonPath('data.0.reversal_transfer', $this->reversal()->transfer_number);
    }

    public function test_the_rest_api_acknowledges_a_review(): void
    {
        $token = $this->approver->createToken('approvals', ['*'])->plainTextToken;
        $this->app['auth']->forgetGuards();

        $this->withToken($token)->postJson("/api/v1/approvals/stock_transfer/{$this->transfer->id}/approve")
            ->assertOk()
            ->assertJsonPath('message', 'Review acknowledged')
            ->assertJsonPath('data.status', 'approved')
            ->assertJsonPath('data.kind', 'review')
            ->assertJsonPath('data.reversal_transfer', null);
    }

    public function test_the_rest_api_refuses_a_rejection_that_cannot_be_reversed(): void
    {
        app(ProductLocationStockService::class)->move($this->bolt->fresh(), $this->binB->id, $this->binA->id, 3);
        $token = $this->approver->createToken('approvals', ['*'])->plainTextToken;
        $this->app['auth']->forgetGuards();

        $this->withToken($token)->postJson("/api/v1/approvals/stock_transfer/{$this->transfer->id}/reject", ['notes' => 'Wrong bin'])
            ->assertStatus(422)
            ->assertJsonPath('error', 'invalid_state')
            ->assertJsonPath('message', "Transfer {$this->transfer->transfer_number} could not be reversed: Insufficient stock at the source location for item {$this->bolt->id}: have 0, transfer requires 3.");

        $this->assertSame(StockTransfer::APPROVAL_PENDING, $this->transfer->fresh()->approval_status);
    }

    public function test_graphql_lists_and_decides_a_review(): void
    {
        $token = $this->approver->createToken('approvals', ['*'])->plainTextToken;
        $this->app['auth']->forgetGuards();

        $this->withToken($token)->postJson('/graphql', ['query' => '{ pendingApprovals { id kind reversal_transfer complete_on_approval transfer_status } }'])
            ->assertOk()
            ->assertJsonPath('data.pendingApprovals.0.id', $this->transfer->id)
            ->assertJsonPath('data.pendingApprovals.0.kind', 'review')
            ->assertJsonPath('data.pendingApprovals.0.reversal_transfer', null)
            ->assertJsonPath('data.pendingApprovals.0.complete_on_approval', false);

        $this->withToken($token)->postJson('/graphql', [
            'query' => "mutation { decideApproval(type: \"stock_transfer\", id: {$this->transfer->id}, decision: \"reject\", notes: \"Wrong bin\") { status kind reversal_transfer transfer_status } }",
        ])
            ->assertOk()
            ->assertJsonPath('data.decideApproval.status', 'rejected')
            ->assertJsonPath('data.decideApproval.kind', 'review')
            ->assertJsonPath('data.decideApproval.reversal_transfer', $this->reversal()->transfer_number)
            ->assertJsonPath('data.decideApproval.transfer_status', 'completed');
    }

    public function test_mcp_lists_and_decides_a_review(): void
    {
        InventorosServer::actingAs($this->approver)
            ->tool(ListPendingApprovalsTool::class, [])
            ->assertOk()
            ->assertSee('"kind":"review"')
            ->assertSee('"reversal_transfer":null');
        $this->app['auth']->forgetGuards();

        InventorosServer::actingAs($this->approver)
            ->tool(DecideApprovalTool::class, ['type' => 'stock_transfer', 'id' => $this->transfer->id, 'decision' => 'approve'])
            ->assertOk()
            ->assertSee("Review acknowledged: transfer {$this->transfer->transfer_number} stays booked.")
            ->assertSee('"kind":"review"');
        $this->assertSame(StockTransfer::APPROVAL_APPROVED, $this->transfer->fresh()->approval_status);
    }

    public function test_mcp_rejects_and_reverses_a_review(): void
    {
        InventorosServer::actingAs($this->approver)
            ->tool(DecideApprovalTool::class, ['type' => 'stock_transfer', 'id' => $this->transfer->id, 'decision' => 'reject', 'notes' => 'Wrong bin'])
            ->assertOk()
            ->assertSee('Rejected and reversed by transfer '.$this->reversal()->transfer_number.': its goods are back in the source location.')
            ->assertSee('"reversal_transfer":"'.$this->reversal()->transfer_number.'"');
    }

    public function test_approvers_are_asked_to_review_and_the_mover_hears_the_outcome(): void
    {
        $number = $this->transfer->transfer_number;

        $request = Notification::where('user_id', $this->approver->id)->where('type', 'approval_requested')->sole();
        $this->assertSame('Review Needed', $request->title);
        $this->assertSame("{$this->mover->name} booked transfer {$number} at the scan station. Review it.", $request->message);
        $this->assertSame('review', $request->data['kind']);
        Mail::assertQueued(ApprovalEmail::class, function (ApprovalEmail $mail) use ($number): bool {
            if (! $mail->hasTo($this->approver->email)) {
                return false;
            }
            $sentence = "{$this->mover->name} booked transfer {$number} at the scan station. Review it.";
            $this->assertStringContainsString($sentence, $mail->render());
            $this->assertStringContainsString($sentence, view('emails.text.approval', $mail->data + ['brandName' => 'Inventoros'])->render());
            $this->assertSame("Review needed: {$number}", $mail->build()->subject);

            return true;
        });

        $this->actingAs($this->approver);
        app(ApprovalService::class)->reject($this->approver, ApprovalService::STOCK_TRANSFER, $this->transfer->id, 'Wrong bin');
        $this->app['auth']->forgetGuards();
        $reversal = $this->reversal()->transfer_number;

        $notice = Notification::where('user_id', $this->mover->id)->where('type', 'approval_rejected')->sole();
        $this->assertSame('Review Rejected and Reversed', $notice->title);
        $this->assertSame("Transfer {$number} was rejected by {$this->approver->name} and reversed by transfer {$reversal}: Wrong bin", $notice->message);
        $this->assertSame('review', $notice->data['kind']);
        $this->assertSame($reversal, $notice->data['reversal_transfer']);
        Mail::assertQueued(ApprovalEmail::class, function (ApprovalEmail $mail) use ($number, $reversal): bool {
            if (! $mail->hasTo($this->mover->email)) {
                return false;
            }
            $sentence = "{$this->approver->name} rejected your transfer {$number} and reversed it by transfer {$reversal}.";
            $this->assertStringContainsString($sentence, $mail->render());
            $this->assertStringContainsString($sentence, view('emails.text.approval', $mail->data + ['brandName' => 'Inventoros'])->render());
            $this->assertSame("Rejected and reversed: {$number}", $mail->build()->subject);

            return true;
        });
    }

    public function test_the_mover_hears_a_review_was_acknowledged(): void
    {
        $number = $this->transfer->transfer_number;
        $this->actingAs($this->approver);
        app(ApprovalService::class)->approve($this->approver, ApprovalService::STOCK_TRANSFER, $this->transfer->id);
        $this->app['auth']->forgetGuards();

        $notice = Notification::where('user_id', $this->mover->id)->where('type', 'approval_approved')->sole();
        $this->assertSame('Review Acknowledged', $notice->title);
        $this->assertSame("Transfer {$number} was acknowledged by {$this->approver->name}.", $notice->message);
        Mail::assertQueued(ApprovalEmail::class, function (ApprovalEmail $mail) use ($number): bool {
            if (! $mail->hasTo($this->mover->email)) {
                return false;
            }
            $sentence = "{$this->approver->name} acknowledged your transfer {$number}.";
            $this->assertStringContainsString($sentence, $mail->render());
            $this->assertStringContainsString($sentence, view('emails.text.approval', $mail->data + ['brandName' => 'Inventoros'])->render());
            $this->assertSame("Acknowledged: {$number}", $mail->build()->subject);

            return true;
        });
    }

    public function test_the_hooks_carry_the_kind_and_the_reversal(): void
    {
        $this->assertCount(1, $this->requested);
        [$approval, $subject] = $this->requested[0];
        $this->assertSame('review', $approval['kind']);
        $this->assertNull($approval['reversal_transfer']);
        $this->assertTrue($subject->is($this->transfer));

        $this->actingAs($this->approver);
        app(ApprovalService::class)->reject($this->approver, ApprovalService::STOCK_TRANSFER, $this->transfer->id, 'Wrong bin');
        $this->app['auth']->forgetGuards();

        $this->assertCount(1, $this->decided, 'the reversal raises no request or decision of its own');
        $this->assertCount(1, $this->requested);
        [$approval, , $status] = $this->decided[0];
        $this->assertSame('rejected', $status);
        $this->assertSame('review', $approval['kind']);
        $this->assertSame($this->reversal()->transfer_number, $approval['reversal_transfer']);
    }

    private function reversal(): StockTransfer
    {
        return StockTransfer::whereKeyNot($this->transfer->id)->sole();
    }
}
