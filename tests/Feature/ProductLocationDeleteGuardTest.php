<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Auth\Organization;
use App\Models\Inventory\Product;
use App\Models\Inventory\ProductLocation;
use App\Models\Inventory\ProductLocationStock;
use App\Models\Inventory\ProductVariant;
use App\Models\Inventory\StockAudit;
use App\Models\Inventory\StockAuditItem;
use App\Models\Inventory\StockTransfer;
use App\Models\Inventory\VariantLocationStock;
use App\Models\Role;
use App\Models\System\SystemSetting;
use App\Models\User;
use App\Services\StockTransferService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * A location that still holds stock in a bin must not be deletable — locations
 * are soft-deleted, so the product_location_stocks cascade never fires and the
 * stock would be stranded against a trashed location. The same goes for one
 * that an open stock transfer leaves from or arrives at. The web app and the
 * REST API apply the same rule.
 */
class ProductLocationDeleteGuardTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        SystemSetting::set('installed', true, 'boolean');

        $this->org = Organization::create([
            'name' => 'Loc Org', 'email' => 'l@org.com', 'currency' => 'USD', 'timezone' => 'UTC',
        ]);
        $this->admin = User::create([
            'name' => 'Admin', 'email' => 'admin@l.com', 'password' => bcrypt('x'),
            'organization_id' => $this->org->id, 'role' => 'admin',
        ]);
        $role = Role::firstOrCreate(
            ['slug' => 'loc-admin'],
            ['name' => 'Loc Admin', 'is_system' => false, 'permissions' => ['manage_locations']],
        );
        $this->admin->roles()->syncWithoutDetaching([$role->id]);
    }

    public function test_cannot_delete_a_location_that_still_holds_stock_in_a_bin(): void
    {
        $primary = ProductLocation::create(['organization_id' => $this->org->id, 'name' => 'A', 'code' => 'A', 'is_active' => true]);
        $overflow = ProductLocation::create(['organization_id' => $this->org->id, 'name' => 'B', 'code' => 'B', 'is_active' => true]);

        // Product's primary location is A, but 5 units sit in a bin at B (e.g.
        // after a transfer). B is nobody's primary, but it holds stock.
        $product = Product::create([
            'organization_id' => $this->org->id, 'sku' => 'P-1', 'name' => 'P',
            'price' => 10, 'currency' => 'USD', 'stock' => 5, 'location_id' => $primary->id, 'is_active' => true,
        ]);
        ProductLocationStock::create([
            'organization_id' => $this->org->id, 'product_id' => $product->id,
            'location_id' => $overflow->id, 'quantity' => 5,
        ]);

        $this->actingAs($this->admin)
            ->delete(route('locations.destroy', $overflow))
            ->assertSessionHasErrors('location');

        $this->assertDatabaseHas('product_locations', ['id' => $overflow->id, 'deleted_at' => null]);
    }

    public function test_can_delete_an_empty_location(): void
    {
        $empty = ProductLocation::create(['organization_id' => $this->org->id, 'name' => 'Empty', 'code' => 'E', 'is_active' => true]);

        $this->actingAs($this->admin)
            ->delete(route('locations.destroy', $empty))
            ->assertSessionHas('success');

        $this->assertSoftDeleted('product_locations', ['id' => $empty->id]);
    }

    public function test_the_api_refuses_to_delete_a_location_that_still_holds_stock(): void
    {
        [$from, $to] = [$this->location('A'), $this->location('B')];
        $product = $this->product($from, 5);
        ProductLocationStock::create([
            'organization_id' => $this->org->id, 'product_id' => $product->id, 'location_id' => $to->id, 'quantity' => 5,
        ]);

        Sanctum::actingAs($this->admin, ['*']);
        $this->deleteJson("/api/v1/locations/{$to->id}")
            ->assertStatus(422)
            ->assertJsonPath('error', 'has_stock');

        $this->assertNotSoftDeleted('product_locations', ['id' => $to->id]);
    }

    public function test_the_api_refuses_to_delete_a_location_that_still_holds_variant_stock(): void
    {
        [$from, $to] = [$this->location('A'), $this->location('B')];
        $product = $this->product($from, 0);
        $variant = ProductVariant::create([
            'organization_id' => $this->org->id, 'product_id' => $product->id, 'sku' => 'V', 'title' => 'V',
            'option_values' => ['Size' => 'S'], 'stock' => 2, 'is_active' => true,
        ]);
        VariantLocationStock::create([
            'organization_id' => $this->org->id, 'product_variant_id' => $variant->id, 'location_id' => $to->id, 'quantity' => 2,
        ]);

        Sanctum::actingAs($this->admin, ['*']);
        $this->deleteJson("/api/v1/locations/{$to->id}")
            ->assertStatus(422)
            ->assertJsonPath('error', 'has_stock');

        $this->assertNotSoftDeleted('product_locations', ['id' => $to->id]);
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function openTransfers(): iterable
    {
        foreach (['web', 'api'] as $surface) {
            foreach (['pending', 'prepared', 'in_transit'] as $status) {
                foreach (['from', 'to'] as $end) {
                    yield "{$surface}, {$status}, {$end}" => [$surface, $status, $end];
                }
            }
        }
    }

    #[DataProvider('openTransfers')]
    public function test_a_location_with_an_open_transfer_cannot_be_deleted(string $surface, string $status, string $end): void
    {
        $locations = ['from' => $this->location('A'), 'to' => $this->location('B')];
        $this->transfer($locations['from'], $locations['to'], $status);

        $this->assertDeletionRefused($surface, $locations[$end]);
    }

    #[DataProvider('surfaces')]
    public function test_a_location_can_be_deleted_once_its_transfers_are_finished(string $surface): void
    {
        [$from, $to] = [$this->location('A'), $this->location('B')];
        $this->transfer($from, $to, 'completed');
        $this->transfer($from, $to, 'cancelled');

        if ($surface === 'web') {
            $this->actingAs($this->admin)->delete(route('locations.destroy', $to))->assertSessionHas('success');
        } else {
            Sanctum::actingAs($this->admin, ['*']);
            $this->deleteJson("/api/v1/locations/{$to->id}")->assertOk();
        }

        $this->assertSoftDeleted('product_locations', ['id' => $to->id]);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function surfaces(): iterable
    {
        yield 'web' => ['web'];
        yield 'api' => ['api'];
    }

    /**
     * The whole story: goods on the road can still be received after someone
     * tries to delete their destination.
     */
    public function test_goods_in_transit_can_still_be_received_after_a_refused_deletion(): void
    {
        [$from, $to] = [$this->location('A'), $this->location('B')];
        $product = $this->product($from, 50);
        $this->actingAs($this->admin);
        $transfers = app(StockTransferService::class);
        $transfer = $transfers->create($this->org->id, $this->admin, [
            'from_location_id' => $from->id, 'to_location_id' => $to->id,
            'items' => [['product_id' => $product->id, 'quantity' => 10]],
        ]);
        $transfers->ship($transfer, $this->admin);

        $this->delete(route('locations.destroy', $to))->assertSessionHasErrors('location');
        $transfers->complete($transfer->fresh(), $this->admin);

        $this->assertSame(50, (int) $product->fresh()->stock);
        $this->assertSame(10, (int) ProductLocationStock::where('location_id', $to->id)->sum('quantity'));
    }

    public function test_a_transfer_is_not_created_for_a_location_deleted_meanwhile(): void
    {
        $from = $this->location('FROM');
        $to = $this->location('TO');
        $product = $this->product($from, 5);

        // Deleted after the locations were checked, before the lock is held.
        \Illuminate\Support\Facades\Event::listen(
            \Illuminate\Database\Events\TransactionBeginning::class,
            fn () => \Illuminate\Support\Facades\DB::table('product_locations')->where('id', $to->id)->update(['deleted_at' => now()]),
        );

        try {
            app(\App\Services\StockTransferService::class)->create($this->admin->organization_id, $this->admin, [
                'from_location_id' => $from->id, 'to_location_id' => $to->id,
                'items' => [['product_id' => $product->id, 'quantity' => 1]],
            ]);
            $this->fail('Expected the deleted location to be refused.');
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException) {
            $this->assertSame(0, StockTransfer::count());
        }
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function openAudits(): iterable
    {
        foreach (['web', 'api'] as $surface) {
            foreach (['draft', 'in_progress'] as $status) {
                foreach (['audit', 'item'] as $scope) {
                    yield "{$surface}, {$status}, {$scope}" => [$surface, $status, $scope];
                }
            }
        }
    }

    /**
     * Completing an audit books its variances against the bin, which cannot
     * be found once the location is trashed.
     */
    #[DataProvider('openAudits')]
    public function test_a_location_an_open_audit_counts_cannot_be_deleted(string $surface, string $status, string $scope): void
    {
        $location = $this->location('A');
        $this->audit($location, $status, $scope);

        $this->assertDeletionRefused($surface, $location, 'has_open_audits');
    }

    #[DataProvider('surfaces')]
    public function test_a_location_can_be_deleted_once_its_audits_are_closed(string $surface): void
    {
        $location = $this->location('A');
        $this->audit($location, 'completed', 'audit');
        $this->audit($location, 'cancelled', 'item');

        if ($surface === 'web') {
            $this->actingAs($this->admin)->delete(route('locations.destroy', $location))->assertSessionHas('success');
        } else {
            Sanctum::actingAs($this->admin, ['*']);
            $this->deleteJson("/api/v1/locations/{$location->id}")->assertOk();
        }

        $this->assertSoftDeleted('product_locations', ['id' => $location->id]);
    }

    private function audit(ProductLocation $location, string $status, string $scope): StockAudit
    {
        $audit = StockAudit::create([
            'organization_id' => $this->org->id, 'audit_number' => StockAudit::generateAuditNumber($this->org->id),
            'name' => 'Count', 'status' => $status, 'audit_type' => 'spot', 'created_by' => $this->admin->id,
            'warehouse_location_id' => $scope === 'audit' ? $location->id : null,
        ]);

        if ($scope === 'item') {
            $other = $this->location('OTHER-'.$audit->id);
            StockAuditItem::create([
                'stock_audit_id' => $audit->id, 'product_id' => $this->product($other, 0, 'AUDIT-'.$audit->id)->id,
                'location_id' => $location->id, 'system_quantity' => 0,
            ]);
        }

        return $audit;
    }

    private function assertDeletionRefused(string $surface, ProductLocation $location, string $code = 'has_open_transfers'): void
    {
        if ($surface === 'web') {
            $this->actingAs($this->admin)->delete(route('locations.destroy', $location))->assertSessionHasErrors('location');
        } else {
            Sanctum::actingAs($this->admin, ['*']);
            $this->deleteJson("/api/v1/locations/{$location->id}")
                ->assertStatus(422)
                ->assertJsonPath('error', $code);
        }

        $this->assertNotSoftDeleted('product_locations', ['id' => $location->id]);
    }

    private function location(string $code): ProductLocation
    {
        return ProductLocation::create(['organization_id' => $this->org->id, 'name' => $code, 'code' => $code, 'is_active' => true]);
    }

    private function product(ProductLocation $primary, int $stock, string $sku = 'P-1'): Product
    {
        return Product::create([
            'organization_id' => $this->org->id, 'sku' => $sku, 'name' => 'P',
            'price' => 10, 'currency' => 'USD', 'stock' => $stock, 'location_id' => $primary->id, 'is_active' => true,
        ]);
    }

    private function transfer(ProductLocation $from, ProductLocation $to, string $status): StockTransfer
    {
        return StockTransfer::create([
            'organization_id' => $this->org->id, 'transfer_number' => StockTransfer::generateTransferNumber($this->org->id),
            'from_location_id' => $from->id, 'to_location_id' => $to->id, 'transferred_by' => $this->admin->id, 'status' => $status,
        ]);
    }
}
