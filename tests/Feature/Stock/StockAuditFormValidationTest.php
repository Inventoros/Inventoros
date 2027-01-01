<?php

declare(strict_types=1);

namespace Tests\Feature\Stock;

use App\Models\Inventory\StockAudit;
use App\Models\Inventory\StockAuditItem;
use App\Models\User;
use App\Services\StockAuditService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Api\Concerns\BuildsApiFixtures;
use Tests\TestCase;

/**
 * Field errors, not server errors or silent changes, for out-of-range input
 * on the stock audit screens.
 */
class StockAuditFormValidationTest extends TestCase
{
    use BuildsApiFixtures, RefreshDatabase;

    private User $admin;

    private StockAudit $audit;

    private StockAuditItem $item;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->markInstalled();
        $org = $this->makeOrganization();
        $this->admin = $this->makeAdmin($org);
        $product = $this->makeProduct($org, ['stock' => 20]);
        $service = app(StockAuditService::class);
        $this->audit = $service->create($org->id, $this->admin, [
            'name' => 'Shelf count', 'audit_type' => 'spot', 'product_ids' => [$product->id],
        ]);
        $service->start($this->audit, $this->admin);
        $this->item = $this->audit->items()->sole();
    }

    public function test_a_count_beyond_the_column_range_is_a_field_error(): void
    {
        $this->actingAs($this->admin)
            ->postJson(route('stock-audits.items.count', ['stockAudit' => $this->audit, 'item' => $this->item]), ['counted_quantity' => 2147483648])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('counted_quantity');

        $this->assertNull($this->item->fresh()->counted_quantity);
    }

    public function test_another_organizations_location_or_products_are_field_errors_on_a_new_audit(): void
    {
        $other = $this->makeOrganization('Other');
        $theirLocation = $this->makeLocation($other, 'Their bin');
        $theirProduct = $this->makeProduct($other);
        $before = StockAudit::count();

        $this->actingAs($this->admin)->post(route('stock-audits.store'), [
            'name' => 'Count', 'audit_type' => 'spot', 'warehouse_location_id' => $theirLocation->id,
        ])->assertSessionHasErrors('warehouse_location_id');

        $this->actingAs($this->admin)->post(route('stock-audits.store'), [
            'name' => 'Count', 'audit_type' => 'spot', 'product_ids' => [$theirProduct->id],
        ])->assertSessionHasErrors('product_ids.0');

        $this->assertSame($before, StockAudit::count());
    }

    public function test_another_organizations_location_is_a_field_error_on_a_draft_edit(): void
    {
        $draft = app(StockAuditService::class)->create((int) $this->admin->organization_id, $this->admin, ['name' => 'Draft', 'audit_type' => 'full']);
        $theirLocation = $this->makeLocation($this->makeOrganization('Other'), 'Their bin');

        $this->actingAs($this->admin)->put(route('stock-audits.update', $draft), [
            'name' => 'Draft', 'audit_type' => 'full', 'warehouse_location_id' => $theirLocation->id,
        ])->assertSessionHasErrors('warehouse_location_id');

        $this->assertNull($draft->fresh()->warehouse_location_id);
    }

    public function test_a_draft_whose_location_was_archived_can_still_be_renamed(): void
    {
        $location = $this->makeLocation($this->admin->organization, 'Back bin');
        $draft = app(StockAuditService::class)->create((int) $this->admin->organization_id, $this->admin, [
            'name' => 'Draft', 'audit_type' => 'full', 'warehouse_location_id' => $location->id,
        ]);
        $location->delete();

        // The edit form sends the draft's location back unchanged.
        $this->actingAs($this->admin)->put(route('stock-audits.update', $draft), [
            'name' => 'Draft renamed', 'audit_type' => 'full', 'warehouse_location_id' => $location->id,
        ])->assertSessionHasNoErrors();

        $this->assertSame('Draft renamed', $draft->fresh()->name);
        $this->assertSame($location->id, $draft->fresh()->warehouse_location_id);
    }

    public function test_a_draft_cannot_be_moved_to_an_archived_location(): void
    {
        $draft = app(StockAuditService::class)->create((int) $this->admin->organization_id, $this->admin, ['name' => 'Draft', 'audit_type' => 'full']);
        $archived = $this->makeLocation($this->admin->organization, 'Old bin');
        $archived->delete();

        $this->actingAs($this->admin)->put(route('stock-audits.update', $draft), [
            'name' => 'Draft', 'audit_type' => 'full', 'warehouse_location_id' => $archived->id,
        ])->assertSessionHasErrors('warehouse_location_id');
    }
}
