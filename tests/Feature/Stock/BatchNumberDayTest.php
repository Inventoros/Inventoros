<?php

declare(strict_types=1);

namespace Tests\Feature\Stock;

use App\Models\Inventory\ProductBatch;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Feature\Warehouses\WarehouseAccessFixture;
use Tests\TestCase;

/**
 * A generated batch number carries the organization's day, not the server's.
 */
class BatchNumberDayTest extends TestCase
{
    use RefreshDatabase;
    use WarehouseAccessFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWarehouseAccess();
        // Auckland is 13 hours ahead of UTC on 31 December.
        $this->organization->update(['timezone' => 'Pacific/Auckland']);
        $this->travelTo(Carbon::parse('2026-12-31 20:00:00', 'UTC'));
    }

    public function test_a_batch_is_numbered_on_the_organizations_day(): void
    {
        $this->assertSame('BATCH-20270101-0001', ProductBatch::generateBatchNumber($this->organization->id));

        ProductBatch::create([
            'organization_id' => $this->organization->id, 'product_id' => $this->productA->id,
            'batch_number' => 'BATCH-20270101-0001', 'quantity' => 1,
        ]);
        $this->assertSame('BATCH-20270101-0002', ProductBatch::generateBatchNumber($this->organization->id));
    }
}
