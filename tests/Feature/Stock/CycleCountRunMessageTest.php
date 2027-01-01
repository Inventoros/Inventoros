<?php

declare(strict_types=1);

namespace Tests\Feature\Stock;

use App\Models\Inventory\CycleCountSchedule;
use App\Models\Inventory\StockAudit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Warehouses\WarehouseAccessFixture;
use Tests\TestCase;

/**
 * Running a cycle count now reports the audit it created in the user's
 * language.
 */
class CycleCountRunMessageTest extends TestCase
{
    use RefreshDatabase;
    use WarehouseAccessFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->setUpWarehouseAccess();
    }

    private function runNow(string $locale): string
    {
        $schedule = CycleCountSchedule::create([
            'organization_id' => $this->organization->id, 'name' => 'Shelf count '.$locale, 'frequency' => 'daily',
            'scope_type' => 'all', 'products_per_run' => 2, 'assigned_to' => $this->admin->id, 'is_active' => true,
            'next_run_at' => now()->addWeek(), 'created_by' => $this->admin->id,
        ]);

        $response = $this->actingAs($this->admin)->withUnencryptedCookie('locale', $locale)
            ->post(route('cycle-counts.run', $schedule))
            ->assertRedirect();
        $audit = StockAudit::where('cycle_count_schedule_id', $schedule->id)->sole();
        $message = (string) $response->baseResponse->getSession()->get('success');
        $this->assertStringContainsString($audit->audit_number, $message);
        $this->assertStringContainsString('2', $message);

        return $message;
    }

    public function test_the_run_message_is_translated(): void
    {
        $this->assertStringStartsWith('Cycle count ', $this->runNow('en'));

        $french = $this->runNow('fr');
        $this->assertStringNotContainsString('created with', $french);
        $this->assertStringContainsString('Inventaire cyclique', $french);
    }
}
