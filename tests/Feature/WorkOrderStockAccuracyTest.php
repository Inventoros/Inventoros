<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Exceptions\InsufficientStockException;
use App\Exceptions\InvalidStateException;
use App\Models\Auth\Organization;
use App\Models\Inventory\Product;
use App\Models\Inventory\ProductBatch;
use App\Models\Inventory\ProductComponent;
use App\Models\Inventory\ProductLocation;
use App\Models\Inventory\ProductSerial;
use App\Models\Inventory\WorkOrder;
use App\Models\System\SystemSetting;
use App\Models\User;
use App\Services\StockReservationService;
use App\Services\WorkOrderService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Completing a work order takes exactly the components it needs, and never
 * the serials or batch units an active reservation holds for someone else.
 */
final class WorkOrderStockAccuracyTest extends TestCase
{
    use RefreshDatabase;

    private Organization $organization;

    private User $admin;

    private ProductLocation $location;

    private WorkOrderService $workOrders;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        SystemSetting::set('installed', true, 'boolean');

        $this->organization = Organization::factory()->create();
        $this->admin = User::factory()->admin()->forOrganization($this->organization->id)->create();
        $this->location = ProductLocation::factory()->create(['organization_id' => $this->organization->id]);
        $this->workOrders = app(WorkOrderService::class);
        $this->actingAs($this->admin);
    }

    /**
     * @return iterable<string, array{int, int, float, int}>
     */
    public static function partialCompletions(): iterable
    {
        yield '55 of 100, one each' => [100, 55, 1, 55];
        yield '7 of 25, one each' => [25, 7, 1, 7];
        yield '29 of 50, three each' => [50, 29, 3, 87];
        yield '7 of 10, 1.1 each' => [10, 7, 1.1, 8];
        yield '1 of 3, a part unit is still rounded up' => [3, 1, 0.5, 1];
        yield 'all of them' => [10, 10, 1, 10];
    }

    #[DataProvider('partialCompletions')]
    public function test_a_partial_completion_consumes_exactly_what_was_used(int $ordered, int $produced, float $perUnit, int $expected): void
    {
        $component = $this->product(['stock' => 1000]);
        $order = $this->startedOrder($component, $ordered, $perUnit);

        $this->workOrders->complete($order, ['quantity_produced' => $produced], $this->admin);

        $this->assertSame(1000 - $expected, (int) $component->fresh()->stock);
        $this->assertSame($expected, (int) $order->items()->sole()->quantity_consumed);
    }

    public function test_a_work_order_skips_a_reserved_serial(): void
    {
        $component = $this->product(['stock' => 2, 'tracking_type' => 'serial']);
        $held = $this->serial($component, 'S1');
        $free = $this->serial($component, 'S2');
        $this->reserve($component, 1, serial: $held);

        $this->workOrders->complete($this->startedOrder($component, 1), [], $this->admin);

        $this->assertSame('available', $held->fresh()->status);
        $this->assertSame('consumed', $free->fresh()->status);
    }

    public function test_a_reserved_serial_cannot_be_chosen(): void
    {
        $component = $this->product(['stock' => 2, 'tracking_type' => 'serial']);
        $held = $this->serial($component, 'S1');
        $this->serial($component, 'S2');
        $this->reserve($component, 1, serial: $held);
        $order = $this->startedOrder($component, 1);

        try {
            $this->workOrders->complete($order, ['allocations' => [
                ['work_order_item_id' => $order->items()->sole()->id, 'serial_ids' => [$held->id]],
            ]], $this->admin);
            $this->fail('A reserved serial was consumed.');
        } catch (InvalidStateException $e) {
            $this->assertSame('serial_unavailable', $e->errorCode);
        }

        $this->assertSame('available', $held->fresh()->status);
        $this->assertSame(2, (int) $component->fresh()->stock);
        $this->assertSame('in_progress', $order->fresh()->status);
    }

    public function test_a_work_order_skips_reserved_batch_units(): void
    {
        $component = $this->product(['stock' => 10, 'tracking_type' => 'batch']);
        $held = $this->batch($component, 'X1', 5, '2030-01-01');
        $free = $this->batch($component, 'X2', 5, '2031-01-01');
        $this->reserve($component, 4, batch: $held);

        $this->workOrders->complete($this->startedOrder($component, 5), [], $this->admin);

        $this->assertSame(4, $held->fresh()->quantity);
        $this->assertSame(1, $free->fresh()->quantity);
    }

    public function test_reserved_batch_units_cannot_be_chosen(): void
    {
        $component = $this->product(['stock' => 10, 'tracking_type' => 'batch']);
        $held = $this->batch($component, 'X1', 5, '2030-01-01');
        $this->batch($component, 'X2', 5, '2031-01-01');
        $this->reserve($component, 4, batch: $held);
        $order = $this->startedOrder($component, 2);

        try {
            $this->workOrders->complete($order, ['allocations' => [
                ['work_order_item_id' => $order->items()->sole()->id, 'batches' => [['product_batch_id' => $held->id, 'quantity' => 2]]],
            ]], $this->admin);
            $this->fail('Reserved batch units were consumed.');
        } catch (InsufficientStockException) {
            // Only one unit of the batch is free.
        }

        $this->assertSame(5, $held->fresh()->quantity);
        $this->assertSame(10, (int) $component->fresh()->stock);
    }

    public function test_the_completion_form_does_not_offer_a_reserved_serial(): void
    {
        $component = $this->product(['stock' => 2, 'tracking_type' => 'serial']);
        $held = $this->serial($component, 'S1');
        $free = $this->serial($component, 'S2');
        $this->reserve($component, 1, serial: $held);

        $this->get(route('work-orders.show', $this->startedOrder($component, 1)))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->has('items.0.available_serials', 1)
                ->where('items.0.available_serials.0.id', $free->id));
    }

    public function test_the_completion_form_offers_only_free_batch_units(): void
    {
        $component = $this->product(['stock' => 12, 'tracking_type' => 'batch']);
        $held = $this->batch($component, 'X1', 2, '2030-01-01');
        $partly = $this->batch($component, 'X2', 10, '2031-01-01');
        $this->reserve($component, 2, batch: $held);
        $this->reserve($component, 4, batch: $partly);

        $this->get(route('work-orders.show', $this->startedOrder($component, 1)))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->has('items.0.available_batches', 1)
                ->where('items.0.available_batches.0.id', $partly->id)
                ->where('items.0.available_batches.0.quantity', 6));
    }

    /**
     * The total covers it (an untracked unit), but the only tracked unit is
     * held: the order cannot be started.
     */
    #[DataProvider('trackingTypes')]
    public function test_reserved_tracked_units_do_not_count_when_starting(string $tracking): void
    {
        $component = $this->product(['stock' => 3, 'tracking_type' => $tracking]);
        $tracking === 'serial'
            ? $this->reserve($component, 1, serial: $this->serial($component, 'S1'))
            : $this->reserve($component, 1, batch: $this->batch($component, 'X1', 1, '2030-01-01'));
        $order = $this->order($component, 1);

        $this->expectException(InsufficientStockException::class);
        $this->workOrders->start($order, $this->admin);
    }

    /**
     * @return iterable<string, array{list<string>, int}>
     */
    public static function fractionalLines(): iterable
    {
        yield 'a tenth, two and seven' => [['0.10', '0.20', '0.70'], 1];
        // Added as floats these come to just over 2.
        yield 'four lines making two' => [['0.04', '0.81', '0.93', '0.22'], 2];
    }

    /**
     * Fractional lines of one component that add up to a whole number need
     * exactly that many, however their float sum rounds.
     *
     * @param  list<string>  $quantities
     */
    #[DataProvider('fractionalLines')]
    public function test_fractional_lines_that_add_up_to_a_whole_number_need_only_that_many(array $quantities, int $total): void
    {
        $component = $this->product(['stock' => $total]);
        $order = $this->order($component, 1, (float) $quantities[0]);
        foreach (array_slice($quantities, 1) as $quantity) {
            $order->items()->create(['product_id' => $component->id, 'quantity_required' => $quantity, 'quantity_consumed' => 0]);
        }

        $this->workOrders->start($order, $this->admin);

        $this->assertSame('in_progress', $order->fresh()->status);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function trackingTypes(): iterable
    {
        yield 'serial' => ['serial'];
        yield 'batch' => ['batch'];
    }

    private function product(array $attributes = []): Product
    {
        return Product::factory()->create($attributes + [
            'organization_id' => $this->organization->id, 'location_id' => $this->location->id, 'stock' => 0,
            'type' => 'standard', 'tracking_type' => 'none', 'has_variants' => false, 'is_active' => true,
        ]);
    }

    private function serial(Product $product, string $number): ProductSerial
    {
        return ProductSerial::create(['organization_id' => $this->organization->id, 'product_id' => $product->id, 'serial_number' => $number, 'status' => 'available']);
    }

    private function batch(Product $product, string $number, int $quantity, string $expiry): ProductBatch
    {
        return ProductBatch::create(['organization_id' => $this->organization->id, 'product_id' => $product->id, 'batch_number' => $number, 'quantity' => $quantity, 'expiry_date' => $expiry]);
    }

    private function reserve(Product $product, int $quantity, ?ProductSerial $serial = null, ?ProductBatch $batch = null): void
    {
        app(StockReservationService::class)->reserve($product, null, $quantity, 'booking', 'B1', serial: $serial, batch: $batch);
    }

    private function order(Product $component, int $quantity, float $perUnit = 1): WorkOrder
    {
        $assembly = $this->product(['type' => 'assembly']);
        ProductComponent::create([
            'organization_id' => $this->organization->id, 'parent_product_id' => $assembly->id,
            'component_product_id' => $component->id, 'quantity' => $perUnit,
        ]);

        return $this->workOrders->create($this->admin, ['product_id' => $assembly->id, 'quantity' => $quantity]);
    }

    private function startedOrder(Product $component, int $quantity, float $perUnit = 1): WorkOrder
    {
        $order = $this->order($component, $quantity, $perUnit);
        $this->workOrders->start($order, $this->admin);

        return $order->fresh();
    }
}
