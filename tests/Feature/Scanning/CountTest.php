<?php

declare(strict_types=1);

namespace Tests\Feature\Scanning;

use App\Domains\Scanning\Models\ScanSession;
use App\Domains\Stock\Models\StockAdjustment;
use App\Domains\Stock\Models\StockAuditItem;
use App\Domains\Stock\Services\StockAuditService;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Scanning\Concerns\StationWorld;
use Tests\TestCase;

final class CountTest extends TestCase
{
    use RefreshDatabase;
    use StationWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWorld();
    }

    public function test_scans_add_up_into_the_core_audit_count_and_completion_books_the_difference(): void
    {
        $audit = $this->auditInProgress([$this->bolt->id]);
        $user = $this->workerFor('count');
        $session = $this->sessionId($user, 'count', 'stock_audit', $audit->id);

        $this->scan($user, $session, ['product_id' => $this->bolt->id, 'quantity' => 1])->assertOk()->assertJsonPath('audit.counted', 1);
        $this->scan($user, $session, ['product_id' => $this->bolt->id, 'quantity' => 6])->assertOk()->assertJsonPath('session.lines.0.quantity', 7);

        $item = StockAuditItem::sole();
        $this->assertSame(7, $item->counted_quantity);
        $this->assertSame(-3, $item->discrepancy);
        $this->assertSame($user->id, (int) $item->counted_by);
        $this->assertSame(10, (int) $this->bolt->fresh()->stock, 'counting alone never moves stock');
        $this->assertSame(0, StockAdjustment::count());

        // Completion stays a core step (with its own permission and rules).
        app(StockAuditService::class)->complete($audit->fresh(), $this->admin);
        $this->assertSame(7, (int) $this->bolt->fresh()->stock);
        $this->assertSame('recount', StockAdjustment::sole()->type);
    }

    public function test_recount_starts_the_line_again_from_zero(): void
    {
        $audit = $this->auditInProgress([$this->bolt->id]);
        $user = $this->workerFor('count');
        $session = $this->sessionId($user, 'count', 'stock_audit', $audit->id);

        $this->scan($user, $session, ['product_id' => $this->bolt->id, 'quantity' => 5]);
        $this->scan($user, $session, ['product_id' => $this->bolt->id, 'quantity' => 2, 'reset' => true])->assertOk();

        $this->assertSame(2, StockAuditItem::sole()->counted_quantity);
    }

    public function test_undo_restores_the_previous_count_but_not_a_first_count(): void
    {
        $audit = $this->auditInProgress([$this->bolt->id]);
        $user = $this->workerFor('count');
        $session = $this->sessionId($user, 'count', 'stock_audit', $audit->id);

        $first = $this->scan($user, $session, ['product_id' => $this->bolt->id, 'quantity' => 4])->json('scan.id');
        $second = $this->scan($user, $session, ['product_id' => $this->bolt->id, 'quantity' => 3])->json('scan.id');

        $this->undo($user, $second)->assertOk();
        $this->assertSame(4, StockAuditItem::sole()->counted_quantity);

        $this->undo($user, $first)->assertStatus(422);
        $this->assertSame(4, StockAuditItem::sole()->counted_quantity, 'never turns a count into "uncounted" or zero');
    }

    public function test_a_count_and_its_undo_lock_the_audit_before_its_line(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            $this->markTestSkipped('SQLite takes no row locks.');
        }

        // Core takes the audit's lock before its line's (recordCount(),
        // complete()). A station count that locked the line first could
        // deadlock against a count on the audit page or the completion.
        $audit = $this->auditInProgress([$this->bolt->id]);
        $user = $this->workerFor('count');
        $session = $this->sessionId($user, 'count', 'stock_audit', $audit->id);
        $this->scan($user, $session, ['product_id' => $this->bolt->id, 'quantity' => 4])->assertOk();

        $locks = [];
        DB::listen(function (QueryExecuted $query) use (&$locks): void {
            if (preg_match('/\\bfor (update|share)\\b|lock in share mode/i', $query->sql)
                && preg_match('/\\bfrom\\s+[`"]?(stock_audits|stock_audit_items)[`"]?/i', $query->sql, $table)) {
                $locks[] = $table[1];
            }
        });

        $second = $this->scan($user, $session, ['product_id' => $this->bolt->id, 'quantity' => 3])->assertOk()->json('scan.id');
        $this->assertSame('stock_audits', $locks[0] ?? null, 'the count locks the audit first');

        $locks = [];
        $this->undo($user, $second)->assertOk();
        $this->assertSame('stock_audits', $locks[0] ?? null, 'the undo locks the audit first');
        $this->assertSame(4, StockAuditItem::sole()->counted_quantity);
    }

    public function test_items_outside_the_audit_and_audits_not_in_progress_are_refused(): void
    {
        $nut = $this->product('NUT-1', 'Nut', 3, $this->binB);
        $audit = $this->auditInProgress([$this->bolt->id]);
        $user = $this->workerFor('count');
        $session = $this->sessionId($user, 'count', 'stock_audit', $audit->id);

        $this->scan($user, $session, ['product_id' => $nut->id, 'quantity' => 1])->assertStatus(422);

        $draft = app(StockAuditService::class)->create($this->organization->id, $this->admin, [
            'name' => 'Draft', 'audit_type' => 'spot', 'product_ids' => [$nut->id],
        ]);
        $this->openSession($user, 'count', 'stock_audit', $draft->id)->assertStatus(422);

        app(StockAuditService::class)->complete($audit->fresh(), $this->admin, allowUncounted: true);
        $this->scan($user, $session, ['product_id' => $this->bolt->id, 'quantity' => 1])->assertStatus(422);
    }

    public function test_an_open_count_session_stops_serving_a_user_who_lost_access_to_the_audits_warehouse(): void
    {
        $audit = $this->auditInProgress([$this->bolt->id], $this->binA);
        $user = $this->workerFor('count');
        $session = $this->sessionId($user, 'count', 'stock_audit', $audit->id);
        $scanId = (int) $this->scan($user, $session, ['product_id' => $this->bolt->id, 'quantity' => 4])->assertOk()->json('scan.id');

        // Someone who may access every warehouse keeps counting alongside.
        $other = $this->workerFor('count', ['access_all_warehouses']);
        $otherSession = $this->sessionId($other, 'count', 'stock_audit', $audit->id);

        $user = $this->restrictTo($user, $this->annex);

        $this->app['auth']->forgetGuards();
        $this->actingAs($user)->getJson("/scan/sessions/{$session}")->assertForbidden();
        $this->resolveCode($user, 'BOLT-1', ['session_id' => $session])->assertForbidden();
        $this->scan($user, $session, ['product_id' => $this->bolt->id, 'quantity' => 1])->assertForbidden();
        $this->undo($user, $scanId)->assertForbidden();
        $this->complete($user, $session)->assertForbidden();
        $this->assertSame(4, StockAuditItem::sole()->counted_quantity);
        $this->assertSame(ScanSession::OPEN, ScanSession::find($session)->status);

        // Getting rid of the session stays allowed.
        $this->cancel($user, $session)->assertOk()->assertJsonPath('session.status', 'cancelled');

        $this->app['auth']->forgetGuards();
        $this->actingAs($other)->getJson("/scan/sessions/{$otherSession}")->assertOk();
        $this->scan($other, $otherSession, ['product_id' => $this->bolt->id, 'quantity' => 9, 'reset' => true])->assertOk();
        $this->complete($other, $otherSession)->assertOk()->assertJsonPath('session.status', 'completed');
        $this->assertSame(9, StockAuditItem::sole()->counted_quantity);
    }

    public function test_a_restricted_user_counts_a_whole_warehouse_audit_of_their_own_warehouse_only(): void
    {
        $own = $this->auditInProgress([$this->bolt->id], null, $this->main);
        $nut = $this->product('NUT-1', 'Nut', 4, $this->annexBin);
        $other = $this->auditInProgress([$nut->id], null, $this->annex);
        $this->assertNull($own->warehouse_location_id);

        $user = $this->restrictTo($this->workerFor('count'), $this->main);

        $this->resolveCode($user, $own->audit_number, ['expect' => 'stock_audit'])->assertOk()->assertJsonPath('document.id', $own->id);
        $session = $this->sessionId($user, 'count', 'stock_audit', $own->id);
        $this->app['auth']->forgetGuards();
        $this->actingAs($user)->getJson("/scan/sessions/{$session}")->assertOk();
        $this->scan($user, $session, ['product_id' => $this->bolt->id, 'quantity' => 7])->assertOk();
        $this->complete($user, $session)->assertOk()->assertJsonPath('session.status', 'completed');
        $this->assertSame(7, StockAuditItem::where('stock_audit_id', $own->id)->sole()->counted_quantity);

        $this->resolveCode($user, $other->audit_number, ['expect' => 'stock_audit'])->assertNotFound();
        $this->openSession($user, 'count', 'stock_audit', $other->id)->assertForbidden();
    }

    public function test_counting_respects_the_audits_warehouse_and_permission(): void
    {
        $audit = $this->auditInProgress([$this->bolt->id], $this->binA);

        $this->openSession($this->worker(['view_products']), 'count', 'stock_audit', $audit->id)->assertForbidden();

        $restricted = $this->restrictTo($this->workerFor('count'), $this->annex);
        $this->openSession($restricted, 'count', 'stock_audit', $audit->id)->assertForbidden();
    }
}
