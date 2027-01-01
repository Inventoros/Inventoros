<?php

declare(strict_types=1);

namespace Tests\Feature\Stock;

use App\Models\Inventory\Product;
use App\Models\Inventory\ProductLocation;
use App\Models\Inventory\ProductVariant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\Feature\Reservations\ReservationFixtures;
use Tests\TestCase;

/**
 * The reservations list keeps naming the product, variant and location of a
 * finished hold after they are archived.
 */
class ArchivedReservationHistoryTest extends TestCase
{
    use RefreshDatabase;
    use ReservationFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpReservationWorld();
        $this->withoutVite();
    }

    public function test_a_released_hold_still_names_what_it_held_after_archiving(): void
    {
        $this->hold(2, 'B-1', $this->binB->id);
        $variant = $this->makeVariantProduct('TENT', 5);
        $this->reservations()->reserve($variant->product, $variant, 1, 'rental', 'B-2');
        $this->reservations()->release('rental', 'B-1');
        $this->reservations()->release('rental', 'B-2');

        Product::whereKey($this->product->id)->update(['deleted_at' => now()]);
        ProductVariant::whereKey($variant->id)->update(['deleted_at' => now()]);
        ProductLocation::whereKey($this->binB->id)->update(['deleted_at' => now()]);

        $this->actingAs($this->admin)->get(route('reservations.index', ['status' => 'released']))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('reservations.data', 2)
                ->where('reservations.data.0.variant.title', 'Large')
                ->where('reservations.data.1.product.name', 'Drill')
                ->where('reservations.data.1.location.name', 'Aisle B'));
    }
}
