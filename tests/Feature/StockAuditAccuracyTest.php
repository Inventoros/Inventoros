<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Exceptions\InvalidStateException;
use App\Models\Auth\Organization;
use App\Models\Inventory\CycleCountSchedule;
use App\Models\Inventory\Product;
use App\Models\Inventory\ProductLocation;
use App\Models\Inventory\ProductLocationStock;
use App\Models\Inventory\ProductVariant;
use App\Models\Inventory\StockAdjustment;
use App\Models\Inventory\StockAudit;
use App\Models\Inventory\VariantLocationStock;
use App\Models\System\SystemSetting;
use App\Models\User;
use App\Services\CycleCountService;
use App\Services\StockAuditService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Stock audits keep a working number after one is deleted, count the location
 * they say they count, and never leave a bin below zero.
 */
final class StockAuditAccuracyTest extends TestCase
{
    use RefreshDatabase;

    private Organization $organization;

    private User $admin;

    private ProductLocation $aisleA;

    private ProductLocation $aisleB;

    private StockAuditService $audits;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        SystemSetting::set('installed', true, 'boolean');

        $this->organization = Organization::factory()->create();
        $this->admin = User::factory()->admin()->forOrganization($this->organization->id)->create();
        $this->aisleA = ProductLocation::factory()->create(['organization_id' => $this->organization->id]);
        $this->aisleB = ProductLocation::factory()->create(['organization_id' => $this->organization->id]);
        $this->audits = app(StockAuditService::class);
        $this->actingAs($this->admin);
    }

    // ==================== NUMBERING ====================

    public function test_audits_can_be_created_after_the_newest_draft_is_deleted(): void
    {
        $this->product();
        $data = ['name' => 'Count', 'audit_type' => 'full'];

        $this->post(route('stock-audits.store'), $data)->assertRedirect();
        $this->post(route('stock-audits.store'), $data)->assertRedirect();
        $this->delete(route('stock-audits.destroy', StockAudit::latest('id')->firstOrFail()))->assertRedirect();

        $this->post(route('stock-audits.store'), $data)->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame(['SA-0001', 'SA-0003'], StockAudit::orderBy('id')->pluck('audit_number')->all());
    }

    public function test_a_scheduled_cycle_count_runs_after_the_newest_audit_is_deleted(): void
    {
        $this->product();
        $this->audits->create($this->organization->id, $this->admin, ['name' => 'Count', 'audit_type' => 'full'])->delete();
        $schedule = CycleCountSchedule::create([
            'organization_id' => $this->organization->id, 'name' => 'Daily', 'frequency' => 'daily', 'scope_type' => 'all',
            'products_per_run' => 1, 'is_active' => true, 'next_run_at' => now(), 'created_by' => $this->admin->id,
        ]);

        $this->assertSame('SA-0002', app(CycleCountService::class)->run($schedule)?->audit_number);
    }

    public function test_audit_numbers_keep_counting_past_9999_and_are_per_organization(): void
    {
        $this->product();
        foreach (['SA-9999', 'SA-10000'] as $number) {
            StockAudit::create([
                'organization_id' => $this->organization->id, 'audit_number' => $number, 'name' => $number,
                'status' => 'completed', 'audit_type' => 'full', 'created_by' => $this->admin->id,
            ]);
        }

        $this->assertSame('SA-10001', StockAudit::generateAuditNumber($this->organization->id));
        $this->assertSame('SA-0001', StockAudit::generateAuditNumber(Organization::factory()->create()->id));
    }

    public function test_creating_an_audit_recovers_from_a_number_collision(): void
    {
        $this->product();
        $taken = false;
        StockAudit::creating(function (StockAudit $audit) use (&$taken): void {
            if (! $taken) {
                // Another request takes the number first.
                $taken = true;
                StockAudit::withoutEvents(fn () => StockAudit::create(['name' => 'Other', 'status' => 'draft', 'audit_type' => 'full',
                    'organization_id' => $audit->organization_id, 'audit_number' => $audit->audit_number, 'created_by' => $audit->created_by]));
            }
        });

        $audit = $this->audits->create($this->organization->id, $this->admin, ['name' => 'Count', 'audit_type' => 'full']);

        $this->assertNotNull($audit->fresh());
        $this->assertSame(1, $audit->items()->count());
    }

    // ==================== CHANGING A DRAFT'S LOCATION ====================

    public function test_moving_a_draft_to_another_location_counts_that_location(): void
    {
        $inA = $this->product(['stock' => 10]);
        $this->bin($inA, $this->aisleA, 10);
        $inB = $this->product(['stock' => 7, 'location_id' => $this->aisleB->id]);
        $this->bin($inB, $this->aisleB, 7);
        $audit = $this->audit($this->aisleA);

        $this->moveTo($audit, $this->aisleB);
        $audit = $audit->fresh();

        $line = $audit->items()->sole();
        $this->assertSame($inB->id, $line->product_id);
        $this->assertSame($this->aisleB->id, $line->location_id);
        $this->assertSame(7, $line->system_quantity);

        $this->audits->start($audit, $this->admin);
        $this->audits->recordCount($audit, $line, $this->admin, 7);
        $this->audits->complete($audit->fresh(), $this->admin);

        $this->assertSame([10, 7], [(int) $inA->fresh()->stock, (int) $inB->fresh()->stock]);
        $this->assertSame(0, StockAdjustment::where('type', 'recount')->count());
    }

    public function test_moving_a_draft_keeps_hand_picked_products(): void
    {
        $picked = $this->product(['stock' => 10]);
        $this->bin($picked, $this->aisleA, 6);
        $this->bin($picked, $this->aisleB, 4);
        $this->bin($this->product(['stock' => 5]), $this->aisleA, 5);
        $audit = $this->audit($this->aisleA, ['product_ids' => [$picked->id]]);

        $this->moveTo($audit, $this->aisleB);

        $line = $audit->fresh()->items()->sole();
        $this->assertSame([$picked->id, $this->aisleB->id, 4], [$line->product_id, $line->location_id, $line->system_quantity]);
    }

    public function test_moving_a_draft_to_the_whole_organization_counts_totals(): void
    {
        $product = $this->product(['stock' => 10]);
        $this->bin($product, $this->aisleA, 6);
        $this->bin($product, $this->aisleB, 4);
        $other = $this->product(['stock' => 3, 'location_id' => $this->aisleB->id]);
        $audit = $this->audit($this->aisleA);

        $this->moveTo($audit, null);

        $this->assertSame(
            [$product->id => 10, $other->id => 3],
            $audit->fresh()->items()->orderBy('product_id')->pluck('system_quantity', 'product_id')->all(),
        );
    }

    public function test_moving_a_draft_lists_the_variants_of_the_new_location(): void
    {
        $product = $this->product(['stock' => 0, 'has_variants' => true]);
        $variant = ProductVariant::create(['organization_id' => $this->organization->id, 'product_id' => $product->id, 'sku' => 'V', 'title' => 'V', 'option_values' => ['Size' => 'S'], 'stock' => 9, 'is_active' => true]);
        foreach ([[$this->aisleA, 5], [$this->aisleB, 4]] as [$location, $quantity]) {
            VariantLocationStock::updateOrCreate(
                ['organization_id' => $this->organization->id, 'product_variant_id' => $variant->id, 'location_id' => $location->id],
                ['quantity' => $quantity],
            );
        }
        $audit = $this->audit($this->aisleA);

        $this->moveTo($audit, $this->aisleB);

        $line = $audit->fresh()->items()->sole();
        $this->assertSame([$variant->id, $this->aisleB->id, 4], [$line->product_variant_id, $line->location_id, $line->system_quantity]);
    }

    public function test_editing_a_draft_without_moving_it_leaves_its_lines_alone(): void
    {
        $this->product();
        $audit = $this->audit($this->aisleA);
        $line = $audit->items()->sole();

        $this->moveTo($audit, $this->aisleA);

        $this->assertSame($line->id, $audit->fresh()->items()->sole()->id);
    }

    // ==================== NEGATIVE BINS ====================

    public function test_completing_refuses_to_take_a_bin_below_zero_until_it_is_recounted(): void
    {
        $product = $this->product(['stock' => 60]);
        $this->bin($product, $this->aisleA, 10);
        $this->bin($product, $this->aisleB, 50);
        $audit = $this->audit($this->aisleA);
        $this->audits->start($audit, $this->admin);
        $line = $audit->items()->sole();
        $this->audits->recordCount($audit, $line, $this->admin, 4);
        StockAdjustment::adjust($product, -8, 'manual', allowNegative: false, actor: $this->admin, locationId: $this->aisleA->id);

        try {
            $this->audits->complete($audit->fresh(), $this->admin);
            $this->fail('The audit took the bin below zero.');
        } catch (InvalidStateException $e) {
            $this->assertSame('stock_moved_since_count', $e->errorCode);
        }
        $this->assertSame(2, $this->binned($product, $this->aisleA));
        $this->assertSame(52, (int) $product->fresh()->stock);

        $this->audits->recordCount($audit, $line->fresh(), $this->admin, 1);
        $this->audits->complete($audit->fresh(), $this->admin);

        $this->assertSame(1, $this->binned($product, $this->aisleA));
        $this->assertSame(51, (int) $product->fresh()->stock);
    }

    private function product(array $attributes = []): Product
    {
        return Product::factory()->create($attributes + [
            'organization_id' => $this->organization->id, 'location_id' => $this->aisleA->id, 'stock' => 10,
            'type' => 'standard', 'tracking_type' => 'none', 'has_variants' => false, 'is_active' => true,
        ]);
    }

    private function bin(Product $product, ProductLocation $location, int $quantity): void
    {
        ProductLocationStock::updateOrCreate(
            ['organization_id' => $this->organization->id, 'product_id' => $product->id, 'location_id' => $location->id],
            ['quantity' => $quantity],
        );
    }

    private function binned(Product $product, ProductLocation $location): int
    {
        return (int) ProductLocationStock::where('product_id', $product->id)->where('location_id', $location->id)->value('quantity');
    }

    private function audit(ProductLocation $location, array $data = []): StockAudit
    {
        return $this->audits->create($this->organization->id, $this->admin, $data + [
            'name' => 'Count', 'audit_type' => 'spot', 'warehouse_location_id' => $location->id,
        ]);
    }

    private function moveTo(StockAudit $audit, ?ProductLocation $location): void
    {
        $this->put(route('stock-audits.update', $audit), [
            'name' => 'Count', 'audit_type' => 'spot', 'warehouse_location_id' => $location?->id,
        ])->assertRedirect()->assertSessionHasNoErrors();
    }
}
