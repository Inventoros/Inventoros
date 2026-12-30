<?php

declare(strict_types=1);

namespace Tests\Feature\Scanning;

use App\Domains\Fulfillment\Enums\ShipmentStatus;
use App\Domains\Fulfillment\Models\Shipment;
use App\Domains\Sales\Enums\OrderStatus;
use App\Domains\Sales\Models\Order;
use App\Domains\Sales\Services\OrderService;
use App\Domains\Scanning\Models\Scan;
use App\Domains\Scanning\Models\ScanSession;
use App\Domains\Scanning\Models\ScanSessionLine;
use App\Domains\Scanning\Models\ScanSessionUnit;
use App\Domains\Stock\Models\ProductSerial;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Scanning\Concerns\StationWorld;
use Tests\TestCase;

final class PruneScanHistoryCommandTest extends TestCase
{
    use RefreshDatabase;
    use StationWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWorld();
    }

    public function test_scans_older_than_the_default_window_are_deleted(): void
    {
        [$oldSession, $oldScan] = $this->history(181, ScanSession::COMPLETED);
        [$recentSession, $recentScan] = $this->history(179, ScanSession::CANCELLED);

        $this->artisan('scan:prune-history')->assertSuccessful();

        $this->assertDatabaseMissing('scans', ['id' => $oldScan->id]);
        $this->assertDatabaseMissing('scan_sessions', ['id' => $oldSession->id]);
        $this->assertDatabaseMissing('scan_session_lines', ['scan_session_id' => $oldSession->id]);

        $this->assertDatabaseHas('scans', ['id' => $recentScan->id]);
        $this->assertDatabaseHas('scan_sessions', ['id' => $recentSession->id]);
        $this->assertDatabaseHas('scan_session_lines', ['scan_session_id' => $recentSession->id]);
    }

    public function test_the_window_can_be_shortened(): void
    {
        [$session, $scan] = $this->history(31, ScanSession::COMPLETED);
        [$keptSession, $keptScan] = $this->history(29, ScanSession::COMPLETED);

        $this->artisan('scan:prune-history', ['--days' => 30])->assertSuccessful();

        $this->assertDatabaseMissing('scans', ['id' => $scan->id]);
        $this->assertDatabaseMissing('scan_sessions', ['id' => $session->id]);
        $this->assertDatabaseHas('scans', ['id' => $keptScan->id]);
        $this->assertDatabaseHas('scan_sessions', ['id' => $keptSession->id]);
    }

    public function test_open_sessions_and_their_scans_are_never_deleted(): void
    {
        [$session, $scan] = $this->history(400, ScanSession::OPEN);

        $this->artisan('scan:prune-history', ['--days' => 1])->assertSuccessful();

        $this->assertDatabaseHas('scan_sessions', ['id' => $session->id]);
        $this->assertDatabaseHas('scans', ['id' => $scan->id]);
        $this->assertDatabaseHas('scan_session_lines', ['scan_session_id' => $session->id]);
    }

    public function test_the_pick_session_of_an_unshipped_order_is_kept(): void
    {
        foreach ([OrderStatus::PENDING, OrderStatus::PROCESSING] as $status) {
            [$session, $scan, $unit] = $this->pick($status);

            $this->artisan('scan:prune-history')->assertSuccessful();

            $this->assertDatabaseHas('scan_sessions', ['id' => $session->id]);
            $this->assertDatabaseHas('scan_session_lines', ['scan_session_id' => $session->id]);
            $this->assertDatabaseHas('scan_session_units', ['id' => $unit->id]);
            $this->assertDatabaseMissing('scans', ['id' => $scan->id]);
        }
    }

    public function test_the_pick_session_of_a_finished_or_deleted_order_is_pruned(): void
    {
        $sessions = [];
        foreach ([OrderStatus::DELIVERED, OrderStatus::CANCELLED] as $status) {
            $sessions[] = $this->pick($status);
        }
        // Shipped, and its shipment has left (or was cancelled).
        foreach ([ShipmentStatus::SHIPPED, ShipmentStatus::IN_TRANSIT, ShipmentStatus::DELIVERED, ShipmentStatus::EXCEPTION, ShipmentStatus::CANCELLED] as $shipmentStatus) {
            $sessions[] = $this->pick(OrderStatus::SHIPPED, $shipmentStatus);
        }
        $sessions[] = $deleted = $this->pick(OrderStatus::PROCESSING);
        $deleted[3]->delete();

        $this->artisan('scan:prune-history')->assertSuccessful();

        foreach ($sessions as [$session, , $unit]) {
            $this->assertDatabaseMissing('scan_sessions', ['id' => $session->id]);
            $this->assertDatabaseMissing('scan_session_lines', ['scan_session_id' => $session->id]);
            $this->assertDatabaseMissing('scan_session_units', ['id' => $unit->id]);
        }
    }

    public function test_the_pick_of_a_shipped_order_is_kept_while_its_shipment_has_not_left(): void
    {
        // The order can still be corrected back to processing
        // (revertMistakenShipment), and the shipment can still be verified.
        $kept = [];
        foreach ([ShipmentStatus::PENDING, ShipmentStatus::LABEL_CREATED] as $shipmentStatus) {
            $kept[] = $this->pick(OrderStatus::SHIPPED, $shipmentStatus);
        }

        $this->artisan('scan:prune-history')->assertSuccessful();

        foreach ($kept as [$session, $scan, $unit]) {
            $this->assertDatabaseHas('scan_sessions', ['id' => $session->id]);
            $this->assertDatabaseHas('scan_session_lines', ['scan_session_id' => $session->id]);
            $this->assertDatabaseHas('scan_session_units', ['id' => $unit->id]);
            $this->assertDatabaseMissing('scans', ['id' => $scan->id]);
        }
    }

    public function test_a_pick_is_kept_only_for_its_own_organizations_shipment(): void
    {
        // The session names a shipment id that belongs to another
        // organization: that shipment keeps nothing here.
        $other = $this->makeOrganization('Other');
        $order = $this->order([[$this->bolt, 1]]);
        $order->forceFill(['status' => OrderStatus::SHIPPED->value])->saveQuietly();
        $foreign = Shipment::withoutGlobalScopes()->create([
            'organization_id' => $other->id, 'order_id' => $order->id, 'carrier' => 'manual', 'status' => ShipmentStatus::PENDING->value,
        ]);
        [$session] = $this->history(181, ScanSession::COMPLETED, [
            'workflow' => 'pick', 'reference_type' => 'order', 'reference_id' => $order->id, 'shipment_id' => $foreign->id,
        ]);

        $this->artisan('scan:prune-history')->assertSuccessful();

        $this->assertDatabaseMissing('scan_sessions', ['id' => $session->id]);
    }

    public function test_a_mistaken_shipped_status_corrected_after_pruning_still_lets_the_station_swap_units(): void
    {
        $product = $this->product('CAM', 'Serial CAM', 4, $this->binA);
        $product->forceFill(['tracking_type' => 'serial'])->save();
        $serials = [];
        for ($i = 1; $i <= 4; $i++) {
            $serials[] = ProductSerial::create([
                'organization_id' => $this->organization->id, 'product_id' => $product->id,
                'serial_number' => "CAM-{$i}", 'status' => ProductSerial::STATUS_AVAILABLE,
            ]);
        }
        $order = $this->order([[$product->fresh(), 2]]);
        $picker = $this->workerFor('pick', ['edit_products']);

        // The station picks one unit into a shipment that has not left.
        $pick = $this->sessionId($picker, 'pick', 'order', $order->id);
        $this->scan($picker, $pick, ['product_id' => $product->id, 'serial_id' => $serials[0]->id, 'location_id' => $this->binA->id, 'quantity' => 1])->assertOk();
        $this->complete($picker, $pick)->assertOk();
        $this->assertSame(ShipmentStatus::PENDING, Shipment::sole()->status);

        // Marked shipped by hand, and left that way past the window.
        $this->actingAs($this->admin);
        app(OrderService::class)->transitionStatus($order->fresh(), OrderStatus::SHIPPED);
        $this->app['auth']->forgetGuards();
        ScanSession::whereKey($pick)->update(['updated_at' => now()->subDays(181)]);

        $this->artisan('scan:prune-history')->assertSuccessful();
        $this->assertDatabaseHas('scan_sessions', ['id' => $pick]);

        $this->actingAs($this->admin);
        app(OrderService::class)->revertMistakenShipment($order->fresh(), $this->admin);
        $this->app['auth']->forgetGuards();

        // The station's own shipment is still known as its own: a free
        // serial can be swapped in on the rest of the line.
        $next = $this->sessionId($picker, 'pick', 'order', $order->id);
        $this->scan($picker, $next, ['product_id' => $product->id, 'serial_id' => $serials[2]->id, 'location_id' => $this->binA->id, 'quantity' => 1])
            ->assertOk()
            ->assertJsonPath('scan.outcome', 'recorded');
    }

    public function test_a_pick_whose_shipment_was_cancelled_is_pruned_while_its_order_is_open(): void
    {
        [$cancelled, , $cancelledUnit] = $this->pick(OrderStatus::PROCESSING, ShipmentStatus::CANCELLED);
        [$pending, , $pendingUnit] = $this->pick(OrderStatus::PROCESSING, ShipmentStatus::PENDING);

        $this->artisan('scan:prune-history')->assertSuccessful();

        $this->assertDatabaseMissing('scan_sessions', ['id' => $cancelled->id]);
        $this->assertDatabaseMissing('scan_session_lines', ['scan_session_id' => $cancelled->id]);
        $this->assertDatabaseMissing('scan_session_units', ['id' => $cancelledUnit->id]);

        $this->assertDatabaseHas('scan_sessions', ['id' => $pending->id]);
        $this->assertDatabaseHas('scan_session_units', ['id' => $pendingUnit->id]);
    }

    public function test_only_pick_sessions_handed_off_to_a_shipment_are_kept(): void
    {
        $order = $this->order([[$this->bolt, 1]]);
        $reference = ['reference_type' => 'order', 'reference_id' => $order->id];

        [$cancelledPick] = $this->history(181, ScanSession::CANCELLED, ['workflow' => 'pick', ...$reference]);
        [$verify] = $this->history(181, ScanSession::COMPLETED, ['workflow' => 'verify', 'shipment_id' => 1, ...$reference]);
        [$unreferenced] = $this->history(181, ScanSession::COMPLETED, ['workflow' => 'pick', 'shipment_id' => 2]);

        $this->artisan('scan:prune-history')->assertSuccessful();

        foreach ([$cancelledPick, $verify, $unreferenced] as $session) {
            $this->assertDatabaseMissing('scan_sessions', ['id' => $session->id]);
        }
    }

    public function test_a_window_below_one_day_is_refused(): void
    {
        [, $scan] = $this->history(5, ScanSession::COMPLETED);

        $this->artisan('scan:prune-history', ['--days' => 0])->assertFailed();

        $this->assertDatabaseHas('scans', ['id' => $scan->id]);
    }

    public function test_the_cleanup_runs_daily(): void
    {
        $event = collect(app(Schedule::class)->events())
            ->first(fn ($event) => str_contains((string) $event->command, 'scan:prune-history'));

        $this->assertNotNull($event, 'scan:prune-history is not scheduled.');
        $this->assertSame('20 4 * * *', $event->expression);
        $this->assertStringContainsString('--days=180', (string) $event->command);
    }

    public function test_the_retention_comes_from_the_configuration(): void
    {
        config(['scanning.history_days' => 30]);
        [$session, $scan] = $this->history(40, ScanSession::COMPLETED);
        [$keptSession, $keptScan] = $this->history(20, ScanSession::COMPLETED);

        $this->artisan('scan:prune-history')->assertSuccessful();

        $this->assertDatabaseMissing('scans', ['id' => $scan->id]);
        $this->assertDatabaseMissing('scan_sessions', ['id' => $session->id]);
        $this->assertDatabaseHas('scans', ['id' => $keptScan->id]);
        $this->assertDatabaseHas('scan_sessions', ['id' => $keptSession->id]);
    }

    public function test_the_prune_queries_have_indexes(): void
    {
        $columns = fn (string $table) => collect(Schema::getIndexes($table))->pluck('columns')->all();

        $this->assertContains(['created_at'], $columns('scans'));
        $this->assertContains(['status', 'updated_at'], $columns('scan_sessions'));
    }

    /**
     * An old completed pick of an order now in $status, handed off to a
     * shipment now in $shipmentStatus, with one unit on its line.
     *
     * @return array{0: ScanSession, 1: Scan, 2: ScanSessionUnit, 3: Order}
     */
    private function pick(OrderStatus $status, ShipmentStatus $shipmentStatus = ShipmentStatus::PENDING): array
    {
        $order = $this->order([[$this->bolt, 1]]);
        $order->forceFill(['status' => $status->value])->saveQuietly();
        $shipment = Shipment::create([
            'organization_id' => $this->organization->id, 'order_id' => $order->id, 'carrier' => 'manual', 'status' => $shipmentStatus->value,
        ]);

        [$session, $scan, $line] = $this->history(181, ScanSession::COMPLETED, [
            'workflow' => 'pick', 'reference_type' => 'order', 'reference_id' => $order->id, 'shipment_id' => $shipment->id,
        ]);

        $unit = ScanSessionUnit::create([
            'organization_id' => $this->organization->id,
            'scan_session_line_id' => $line->id,
            'quantity' => 1,
        ]);

        return [$session, $scan, $unit, $order];
    }

    /**
     * A session with one line and one scan, all last touched $days ago.
     *
     * @param  array<string, mixed>  $attributes  of the session
     * @return array{0: ScanSession, 1: Scan, 2: ScanSessionLine}
     */
    private function history(int $days, string $status, array $attributes = []): array
    {
        $session = ScanSession::create([
            'organization_id' => $this->organization->id,
            'user_id' => $this->admin->id,
            'workflow' => 'move',
            'status' => $status,
            ...$attributes,
        ]);

        $line = ScanSessionLine::create([
            'organization_id' => $this->organization->id,
            'scan_session_id' => $session->id,
            'line_key' => 'p'.$this->bolt->id,
            'product_id' => $this->bolt->id,
            'expected' => 0,
            'quantity' => 1,
        ]);

        $scan = Scan::create([
            'organization_id' => $this->organization->id,
            'scan_session_id' => $session->id,
            'user_id' => $this->admin->id,
            'client_id' => bin2hex(random_bytes(8)),
            'workflow' => 'move',
            'action' => 'move',
            'outcome' => Scan::APPLIED,
            'quantity' => 1,
            'message' => 'Moved',
        ]);

        $at = now()->subDays($days);
        foreach ([$session, $line, $scan] as $model) {
            $model->newQuery()->whereKey($model->getKey())->update(['created_at' => $at, 'updated_at' => $at]);
        }

        return [$session, $scan, $line];
    }
}
