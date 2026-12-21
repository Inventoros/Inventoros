<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Domains\Catalog\Models\Product;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\User;
use App\Domains\Purchasing\Models\PurchaseOrder;
use App\Domains\Purchasing\Models\Supplier;
use App\Domains\Purchasing\Services\PurchaseOrderService;
use App\Domains\Sales\Services\OrderService;
use App\Domains\Stock\Models\ProductLocation;
use App\Domains\Stock\Models\ProductLocationStock;
use App\Domains\Stock\Models\Warehouse;
use App\Domains\Stock\Services\StockAuditService;
use Database\Seeders\Concerns\RunsOnlyInFixtureEnvironments;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * A fresh organization for one scan station e2e test
 * (e2e/tests/scan-station.spec.ts).
 *
 * The station changes stock, receives purchase orders, creates shipments and
 * counts audits, so each test gets an organization of its own: nothing it
 * does can change what another spec, or another scan station test, sees. The
 * organization has a warehouse with three bins, three binned products, a sent
 * purchase order, a pending order and an in-progress stock audit. Prints the
 * codes the test scans as one SCAN_STATION=<json> line.
 */
final class E2EScanStationSeeder extends Seeder
{
    use RunsOnlyInFixtureEnvironments;

    public const PASSWORD = 'E2EScanPassword123!';

    public function run(): void
    {
        $this->ensureFixtureEnvironment();

        $id = (string) env('E2E_SCAN_STATION_ID');
        if (! Str::isUuid($id)) {
            throw new \InvalidArgumentException('E2E_SCAN_STATION_ID must be a fresh UUID.');
        }

        // Tests seed while other specs write to the same SQLite file: take
        // the write lock up front and wait for it, instead of failing when a
        // deferred transaction cannot upgrade.
        $connection = DB::getDefaultConnection();
        if (DB::connection()->getDriverName() === 'sqlite') {
            config([
                "database.connections.{$connection}.busy_timeout" => 10000,
                "database.connections.{$connection}.transaction_mode" => 'IMMEDIATE',
            ]);
            DB::purge($connection);
        }

        $codes = DB::transaction(fn (): array => $this->organization($id), 3);

        $this->command->line('SCAN_STATION='.json_encode($codes));
    }

    /**
     * @return array<string, string>
     */
    private function organization(string $id): array
    {
        $email = $id.'@scan-station.test';

        $organization = Organization::create([
            'name' => 'Scan station '.$id, 'email' => $email, 'currency' => 'USD', 'timezone' => 'UTC',
        ]);
        $orgId = $organization->id;

        $user = User::create([
            'name' => 'Scan operator', 'email' => $email, 'password' => Hash::make(self::PASSWORD),
            'role' => 'admin', 'organization_id' => $orgId, 'email_verified_at' => now(),
        ]);
        auth()->setUser($user);

        $warehouse = Warehouse::create(['organization_id' => $orgId, 'name' => 'Scan Main', 'code' => 'SCAN-MAIN', 'is_default' => true, 'is_active' => true]);

        $bin = fn (string $code, string $name) => ProductLocation::create([
            'organization_id' => $orgId, 'code' => $code, 'name' => $name, 'warehouse_id' => $warehouse->id, 'is_active' => true,
        ]);
        $binA = $bin('S-A-01', 'Aisle A shelf 1');
        $binB = $bin('S-A-02', 'Aisle A shelf 2');
        $binC = $bin('S-B-01', 'Aisle B shelf 1');

        $product = function (string $sku, string $name, string $barcode, int $stock, ProductLocation $location) use ($orgId): Product {
            $product = Product::create([
                'organization_id' => $orgId, 'sku' => $sku, 'name' => $name, 'barcode' => $barcode, 'price' => 12,
                'purchase_price' => 5, 'currency' => 'USD', 'stock' => $stock, 'min_stock' => 2, 'is_active' => true,
                'location_id' => $location->id,
            ]);
            ProductLocationStock::create(['organization_id' => $orgId, 'product_id' => $product->id, 'location_id' => $location->id, 'quantity' => $stock]);

            return $product;
        };

        $bolt = $product('SCN-BOLT-10', 'Hex bolt M10', '4006381333931', 40, $binA);
        $nut = $product('SCN-NUT-10', 'Hex nut M10', '4006381333948', 60, $binA);
        $washer = $product('SCN-WSH-10', 'Flat washer M10', '4006381333955', 25, $binB);

        $supplier = Supplier::create(['organization_id' => $orgId, 'name' => 'Fastener Supply Co', 'email' => 'orders@fastener.test', 'is_active' => true]);

        $po = $this->guarded(fn () => app(PurchaseOrderService::class)->create($orgId, $user, [
            'supplier_id' => $supplier->id,
            'order_date' => now()->toDateString(),
            'currency' => 'USD',
            'items' => [
                ['product_id' => $bolt->id, 'quantity' => 20, 'unit_cost' => 5],
                ['product_id' => $washer->id, 'quantity' => 50, 'unit_cost' => 1],
            ],
        ]));
        $po->forceFill(['status' => PurchaseOrder::STATUS_SENT, 'sent_at' => now()])->save();

        $order = $this->guarded(fn () => app(OrderService::class)->create([
            'customer_name' => 'Northwind Hardware',
            'status' => 'pending',
            'order_date' => now()->toDateString(),
            'items' => [
                ['product_id' => $bolt->id, 'quantity' => 4, 'unit_price' => 12],
                ['product_id' => $nut->id, 'quantity' => 4, 'unit_price' => 3],
            ],
        ], $user));

        $audits = app(StockAuditService::class);
        $audit = $this->guarded(fn () => $audits->start($audits->create($orgId, $user, [
            'name' => 'Aisle A cycle count',
            'audit_type' => 'cycle',
            'product_ids' => [$bolt->id, $nut->id, $washer->id],
        ]), $user));

        return [
            'email' => $email,
            'password' => self::PASSWORD,
            'po' => $po->po_number,
            'order' => $order->order_number,
            'audit' => $audit->audit_number,
            'bolt' => $bolt->barcode,
            'nut' => $nut->barcode,
            'washer' => $washer->barcode,
            'binA' => 'LOC:'.$binA->code,
            'binB' => 'LOC:'.$binB->code,
            'binC' => 'LOC:'.$binC->code,
        ];
    }

    /**
     * Seeders run unguarded, but the core services rely on mass-assignment
     * rules to drop input such as an order's `items`, so they run guarded.
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    private function guarded(callable $callback): mixed
    {
        $unguarded = Model::isUnguarded();
        Model::reguard();

        try {
            return $callback();
        } finally {
            if ($unguarded) {
                Model::unguard();
            }
        }
    }
}
