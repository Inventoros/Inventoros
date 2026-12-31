<?php

declare(strict_types=1);

namespace Tests\Feature\Stock;

use App\Models\Inventory\StockAudit;
use App\Services\StockAuditService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Warehouses\WarehouseAccessFixture;
use Tests\TestCase;

/**
 * Deleting a draft audit re-reads it under the lock that starting it takes,
 * so a delete that read the draft before someone started it cannot remove
 * the running count.
 */
class StockAuditDraftDeletionTest extends TestCase
{
    use RefreshDatabase;
    use WarehouseAccessFixture;

    private StockAuditService $audits;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->setUpWarehouseAccess();
        $this->audits = app(StockAuditService::class);
    }

    private function draft(): StockAudit
    {
        return $this->audits->create($this->organization->id, $this->admin, [
            'name' => 'Shelf count', 'audit_type' => 'spot', 'product_ids' => [$this->productA->id],
        ]);
    }

    public function test_a_delete_that_read_the_draft_before_it_was_started_is_refused(): void
    {
        $audit = $this->draft();
        // Someone starts the audit just after this request has read it.
        $armed = true;
        StockAudit::retrieved(function (StockAudit $read) use (&$armed, $audit): void {
            if ($armed && $read->id === $audit->id) {
                $armed = false;
                StockAudit::whereKey($audit->id)->update(['status' => 'in_progress', 'started_at' => now()]);
            }
        });

        $this->actingAs($this->admin)->delete(route('stock-audits.destroy', $audit))
            ->assertSessionHas('error');

        $this->assertNotNull(StockAudit::find($audit->id));
        $this->assertSame('in_progress', StockAudit::findOrFail($audit->id)->status);
    }

    public function test_the_web_delete_removes_a_draft_and_refuses_a_started_audit(): void
    {
        $draft = $this->draft();
        $this->actingAs($this->admin)->delete(route('stock-audits.destroy', $draft))
            ->assertRedirect(route('stock-audits.index'));
        $this->assertNull(StockAudit::find($draft->id));

        $started = $this->draft();
        $this->audits->start($started, $this->admin);
        $this->actingAs($this->admin)->delete(route('stock-audits.destroy', $started))
            ->assertRedirect(route('stock-audits.show', $started))
            ->assertSessionHas('error');
        $this->assertNotNull(StockAudit::find($started->id));
    }
}
