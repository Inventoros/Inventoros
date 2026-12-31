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
}
