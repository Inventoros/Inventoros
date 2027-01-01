<?php

declare(strict_types=1);

namespace Tests\Feature\Stock;

use App\Models\Inventory\StockTransfer;
use App\Services\StockTransferService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Feature\Warehouses\WarehouseAccessFixture;
use Tests\TestCase;

/**
 * A transfer number carries the organization's day, not the server's.
 */
class TransferNumberDayTest extends TestCase
{
    use RefreshDatabase;
    use WarehouseAccessFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->setUpWarehouseAccess();
        // Auckland is 13 hours ahead of UTC on 31 December.
        $this->organization->update(['timezone' => 'Pacific/Auckland']);
        $this->travelTo(Carbon::parse('2026-12-31 20:00:00', 'UTC'));
    }

    public function test_a_transfer_is_numbered_on_the_organizations_day(): void
    {
        $this->assertStringStartsWith('ST-20270101-', StockTransfer::generateTransferNumber($this->organization->id));

        $transfer = app(StockTransferService::class)->create($this->organization->id, $this->admin, [
            'from_location_id' => $this->locationA->id, 'to_location_id' => $this->locationB->id,
            'items' => [['product_id' => $this->productA->id, 'quantity' => 1]],
        ]);
        $this->assertStringStartsWith('ST-20270101-', $transfer->transfer_number);
    }
}
