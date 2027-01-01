<?php

declare(strict_types=1);

namespace Tests\Feature\Stock;

use App\Services\StockReservationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Warehouses\WarehouseAccessFixture;
use Tests\TestCase;

/**
 * The owner filter on the reservations list offers only the owners of holds
 * the user can see: holds in a warehouse they do not work in stay hidden,
 * and so do their owners.
 */
class ReservationOwnerFilterAccessTest extends TestCase
{
    use RefreshDatabase;
    use WarehouseAccessFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->setUpWarehouseAccess();
    }

    public function test_the_owner_filter_lists_only_owners_of_visible_holds(): void
    {
        $reservations = app(StockReservationService::class);
        $reservations->reserve($this->productA, null, 2, 'pickup', 'A-1', $this->locationA->id);
        $reservations->reserve($this->productB, null, 3, 'rental', 'B-1', $this->locationB->id);

        $this->actingAs($this->restricted)->get(route('reservations.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('reservations.data', 1)
                ->where('owners', ['pickup']));

        $this->actingAs($this->admin)->get(route('reservations.index'))
            ->assertInertia(fn (Assert $page) => $page->where('owners', ['pickup', 'rental']));
    }
}
