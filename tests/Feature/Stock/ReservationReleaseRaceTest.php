<?php

declare(strict_types=1);

namespace Tests\Feature\Stock;

use App\Models\Inventory\StockReservation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Reservations\ReservationFixtures;
use Tests\TestCase;

/**
 * A hold released by someone else between this request reading it and
 * locking it is reported as no longer active, not as released by this user.
 */
class ReservationReleaseRaceTest extends TestCase
{
    use RefreshDatabase;
    use ReservationFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpReservationWorld();
        $this->withoutVite();
    }

    public function test_a_hold_released_meanwhile_is_reported_as_no_longer_active(): void
    {
        $hold = $this->hold(2, 'B-1');
        $armed = true;
        StockReservation::retrieved(function (StockReservation $read) use (&$armed, $hold): void {
            if ($armed && $read->id === $hold->id) {
                $armed = false;
                StockReservation::whereKey($hold->id)->update(['released_at' => now(), 'release_reason' => 'owner']);
            }
        });

        $this->actingAs($this->admin)->post(route('reservations.release', $hold->id))
            ->assertSessionHas('error')
            ->assertSessionMissing('success');

        $this->assertSame('owner', $hold->fresh()->release_reason);
    }
}
