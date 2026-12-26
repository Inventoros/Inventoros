<?php

declare(strict_types=1);

namespace Tests\Feature\Scanning;

use App\Domains\Fulfillment\Models\Shipment;
use App\Domains\Sales\Contracts\OrderLineEditGuard;
use App\Domains\Sales\Exceptions\InvalidOrderItemException;
use App\Domains\Sales\Models\Order;
use App\Domains\Sales\Services\OrderService;
use App\Domains\Sales\Support\NoOrderLineEditGuard;
use App\Domains\Scanning\Models\ScanSession;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Scanning\Concerns\StationWorld;
use Tests\TestCase;

/**
 * An order's lines are what a pick hands off and what a verify compares
 * with, so editing them while the station works on the order is refused
 * (pick) or noticed (verify).
 */
final class OrderEditsDuringScanTest extends TestCase
{
    use RefreshDatabase;
    use StationWorld;

    private const BEING_PICKED = 'This order is being picked at the scan station. Finish or cancel the pick first.';

    private const CHANGED_WHILE_PICKING = 'This order changed while it was being picked. Cancel this pick and start again.';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWorld();
    }

    public function test_changing_the_lines_is_refused_while_a_pick_session_is_open(): void
    {
        $order = $this->order([[$this->bolt, 3]]);
        $picker = $this->workerFor('pick');
        $session = $this->sessionId($picker, 'pick', 'order', $order->id);

        try {
            $this->replaceLines($order, 2);
            $this->fail('The edit was not refused.');
        } catch (InvalidOrderItemException $e) {
            $this->assertSame(self::BEING_PICKED, $e->getMessage());
        }

        $this->assertSame(3, (int) $order->fresh('items')->items->sole()->quantity);
        $this->assertSame(ScanSession::OPEN, ScanSession::find($session)->status);
    }

    public function test_a_header_only_edit_still_passes_while_picking(): void
    {
        $order = $this->order([[$this->bolt, 3]]);
        $this->sessionId($this->workerFor('pick'), 'pick', 'order', $order->id);
        $itemId = $order->items->sole()->id;

        $this->replaceLines($order, 3);

        $this->assertSame($itemId, $order->fresh('items')->items->sole()->id);
    }

    public function test_the_lines_can_change_again_once_the_pick_is_completed_or_cancelled(): void
    {
        $order = $this->order([[$this->bolt, 3]]);
        $picker = $this->workerFor('pick');

        $session = $this->sessionId($picker, 'pick', 'order', $order->id);
        $this->cancel($picker, $session)->assertOk();
        $this->replaceLines($order, 2);
        $this->assertSame(2, (int) $order->fresh('items')->items->sole()->quantity);

        $other = $this->sessionId($this->workerFor('pick'), 'pick', 'order', $order->id);
        $this->assertNotSame($session, $other);
        $this->scan(ScanSession::find($other)->user, $other, ['product_id' => $this->bolt->id, 'location_id' => $this->binA->id, 'quantity' => 1])->assertOk();
        $this->complete(ScanSession::find($other)->user, $other)->assertOk();

        // The pick handed off a shipment: line edits are refused for that
        // reason now, not because of the station.
        try {
            $this->replaceLines($order, 1);
            $this->fail('The edit was not refused.');
        } catch (InvalidOrderItemException $e) {
            $this->assertNotSame(self::BEING_PICKED, $e->getMessage());
        }

        Shipment::query()->update(['status' => 'cancelled']);
        $this->replaceLines($order, 1);
        $this->assertSame(1, (int) $order->fresh('items')->items->sole()->quantity);
    }

    public function test_an_open_verify_session_does_not_block_edits(): void
    {
        $order = $this->order([[$this->bolt, 3]]);
        $this->sessionId($this->workerFor('verify'), 'verify', 'order', $order->id);

        $this->replaceLines($order, 2);

        $this->assertSame(2, (int) $order->fresh('items')->items->sole()->quantity);
    }

    public function test_the_order_edit_form_shows_the_refusal(): void
    {
        $order = $this->order([[$this->bolt, 3]]);
        $this->sessionId($this->workerFor('pick'), 'pick', 'order', $order->id);

        $this->actingAs($this->admin)
            ->from("/orders/{$order->id}/edit")
            ->put("/orders/{$order->id}", [
                'customer_name' => 'Buyer',
                'status' => 'pending',
                'order_date' => now()->toDateString(),
                'items' => [['product_id' => $this->bolt->id, 'quantity' => 2, 'unit_price' => 10]],
            ])
            ->assertRedirect("/orders/{$order->id}/edit")
            ->assertSessionHas('error', self::BEING_PICKED);

        $this->assertSame(3, (int) $order->fresh('items')->items->sole()->quantity);
    }

    public function test_done_on_a_pick_whose_order_lines_were_replaced_says_the_order_changed(): void
    {
        $order = $this->order([[$this->bolt, 3]]);
        $picker = $this->workerFor('pick');
        $session = $this->sessionId($picker, 'pick', 'order', $order->id);
        $this->scan($picker, $session, ['product_id' => $this->bolt->id, 'location_id' => $this->binA->id, 'quantity' => 2])->assertOk();

        // An edit that got past the guard (made before it existed, or by
        // code that writes the lines itself) gives the lines new ids.
        $this->app->instance(OrderLineEditGuard::class, new NoOrderLineEditGuard);
        $this->replaceLines($order, 4);

        $this->complete($picker, $session)
            ->assertStatus(422)
            ->assertJsonPath('message', self::CHANGED_WHILE_PICKING);

        $this->assertSame(0, Shipment::count());
        $this->assertSame(ScanSession::OPEN, ScanSession::find($session)->status);
    }

    public function test_a_verify_completed_after_the_order_changed_compares_with_the_current_lines(): void
    {
        $order = $this->order([[$this->bolt, 3]]);
        $user = $this->workerFor('verify');
        $session = $this->sessionId($user, 'verify', 'order', $order->id);
        $this->scan($user, $session, ['product_id' => $this->bolt->id, 'quantity' => 3])->assertOk();

        $this->replaceLines($order, 2);

        $this->complete($user, $session)
            ->assertOk()
            ->assertJsonPath('session.summary.result', 'mismatch')
            ->assertJsonPath('session.summary.document_changed', true)
            ->assertJsonPath('session.summary.short.0.expected', 2)
            ->assertJsonPath('session.summary.short.0.scanned', 0);
    }

    public function test_a_verify_of_an_unchanged_order_is_not_flagged(): void
    {
        $order = $this->order([[$this->bolt, 3]]);
        $user = $this->workerFor('verify');
        $session = $this->sessionId($user, 'verify', 'order', $order->id);
        $this->scan($user, $session, ['product_id' => $this->bolt->id, 'quantity' => 3])->assertOk();

        // A header-only edit keeps the lines.
        $this->replaceLines($order, 3);

        $this->complete($user, $session)
            ->assertOk()
            ->assertJsonPath('session.summary.result', 'match')
            ->assertJsonPath('session.summary.document_changed', false);
    }

    private function replaceLines(Order $order, int $quantity): void
    {
        DB::transaction(function () use ($order, $quantity) {
            $locked = Order::withoutGlobalScopes()->whereKey($order->id)->lockForUpdate()->firstOrFail();
            app(OrderService::class)->replaceItems($locked, [
                ['product_id' => $this->bolt->id, 'quantity' => $quantity, 'unit_price' => 10],
            ]);
        });
    }
}
