<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\Auth\Organization;
use App\Models\Auth\OrganizationInvitation;
use App\Models\Inventory\Product;
use App\Models\Inventory\ProductCategory;
use App\Models\Inventory\StockAdjustment;
use App\Models\Inventory\Supplier;
use App\Models\Order\Order;
use App\Models\Purchasing\PurchaseOrder;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Organizations\OrganizationMembershipService;
use Illuminate\Database\Seeder;

/**
 * Run after ScreenshotSeeder, only for the README screenshots.
 *
 * The screenshots are the first thing people see, so the records
 * E2ETestSeeder creates get the names of a demo company instead of
 * "E2E Test ...". Sign in afterwards with SCREENSHOT_EMAIL (the screenshots
 * workflow sets E2E_TEST_EMAIL to it). The E2E suite never runs this, so its
 * fixtures keep their names.
 */
class ScreenshotBrandingSeeder extends Seeder
{
    public const DEMO_COMPANY = 'Northwind Supply Co.';

    public const SCREENSHOT_EMAIL = 'alex@northwind-supply.example';

    public function run(): void
    {
        $organization = Organization::where('name', E2ETestSeeder::TEST_ORG_NAME)->firstOrFail();
        $orgId = $organization->id;

        $organization->forceFill(['name' => self::DEMO_COMPANY])->save();
        $alex = User::where('email', E2ETestSeeder::TEST_EMAIL)->firstOrFail();
        $alex->forceFill(['name' => 'Alex Morgan', 'email' => self::SCREENSHOT_EMAIL])->save();
        // A Northwind address, so the E2E global setup (which looks the staff user up
        // by STAFF_EMAIL) cannot move Sam into its own organization.
        User::where('email', E2ETestSeeder::STAFF_EMAIL)->update(['name' => 'Sam Rivera', 'email' => 'sam@northwind-supply.example']);

        Product::where('organization_id', $orgId)->where('sku', E2ETestSeeder::TEST_PRODUCT_SKU)
            ->update([
                'name' => 'Thermal Shipping Labels 4x6',
                'sku' => 'PKG-LBL-46',
                'category_id' => ProductCategory::where('organization_id', $orgId)->where('name', 'Packaging')->value('id'),
            ]);
        Supplier::where('organization_id', $orgId)->where('code', 'E2E-SUP')
            ->update(['name' => 'Harbor Packaging Co.', 'code' => 'HARBOR']);
        Order::where('organization_id', $orgId)->where('order_number', E2ETestSeeder::STAFF_ORDER_NUMBER)
            ->update(['order_number' => 'ORD-50011', 'customer_name' => 'Ridgeway Outfitters']);
        PurchaseOrder::where('organization_id', $orgId)->where('po_number', E2ETestSeeder::STAFF_PO_NUMBER)
            ->update(['po_number' => 'PO-60007']);

        $lakeshore = Organization::where('name', E2ETestSeeder::CLIENT_ORG_NAME)->firstOrFail();
        $lakeshore->update(['name' => 'Lakeshore Home Goods']);
        User::where('organization_id', $lakeshore->id)->where('email', E2ETestSeeder::CLIENT_MEMBER_EMAIL)
            ->update(['name' => 'Priya Shah', 'email' => 'priya@lakeshore-home.example']);
        OrganizationInvitation::where('organization_id', $lakeshore->id)->where('email', E2ETestSeeder::CLIENT_INVITATION_EMAIL)
            ->update(['email' => 'jordan@lakeshore-home.example']);

        // The Organizations overview shows Northwind first: give it a warehouse.
        Warehouse::firstOrCreate(['organization_id' => $orgId, 'name' => 'Riverside Distribution Center'], ['is_default' => true]);

        $pinecrest = Organization::create(['name' => 'Pinecrest Pet Supply', 'is_active' => true]);
        app(OrganizationMembershipService::class)->add($pinecrest, $alex, 'manager');

        $this->seedClientActivity($lakeshore, $alex, 'Harbor Road Warehouse', [
            'LH-BOWL' => ['Stoneware Serving Bowl', 32, 6],
            'LH-LINEN' => ['Linen Tea Towel Set', 18, 44],
            'LH-BASKET' => ['Woven Storage Basket', 26, 4],
            'LH-TRAY' => ['Oak Serving Tray', 38, 21],
            'LH-MUG' => ['Speckled Ceramic Mug', 14, 56],
        ], [
            'LH-1031' => ['Harbor House Inn', 'LH-MUG', 'pending'],
            'LH-1030' => ['Cedar Lane Kitchen', 'LH-TRAY', 'processing'],
            'LH-1029' => ['Willow Housewares', 'LH-BOWL', 'shipped'],
            'LH-1028' => ['Juniper Guesthouse', 'LH-LINEN', 'delivered'],
        ], receipts: ['LH-MUG' => 12, 'LH-LINEN' => 24]);
        $this->seedClientActivity($pinecrest, $alex, 'Pine Street Warehouse', [
            'PP-LEAD' => ['Braided Rope Leash', 24, 36],
            'PP-MAT' => ['Silicone Feeding Mat', 16, 5],
            'PP-TOY' => ['Canvas Fetch Toy', 12, 48],
        ], [
            'PP-2043' => ['Oak Park Dog Club', 'PP-LEAD', 'pending'],
            'PP-2042' => ['Maple Street Grooming', 'PP-MAT', 'processing'],
            'PP-2041' => ['Trailside Kennels', 'PP-TOY', 'delivered'],
        ], receipts: ['PP-TOY' => 18]);

        $this->command?->info('Screenshot data renamed to '.self::DEMO_COMPANY.'.');
    }

    /**
     * @param  array<string, array{string, int, int}>  $catalog  Name, price and opening stock by SKU
     * @param  array<string, array{string, string, string}>  $orders  Customer, SKU and status by order number
     * @param  array<string, int>  $receipts  Units received by SKU
     */
    private function seedClientActivity(Organization $organization, User $user, string $warehouseName, array $catalog, array $orders, array $receipts): void
    {
        $warehouse = Warehouse::create([
            'organization_id' => $organization->id, 'name' => $warehouseName, 'is_default' => true,
        ]);
        $products = [];
        foreach ($catalog as $sku => [$name, $price, $stock]) {
            $products[$sku] = $organization->products()->create([
                'sku' => $sku, 'name' => $name, 'price' => $price, 'stock' => $stock,
                'min_stock' => 10, 'currency' => 'USD', 'is_active' => true,
            ]);
        }
        foreach ($receipts as $sku => $quantity) {
            StockAdjustment::adjust($products[$sku], $quantity, 'purchase', 'Supplier delivery', actor: $user);
        }

        $orderedAt = now()->subDay();
        foreach ($orders as $number => [$customer, $sku, $status]) {
            $product = $products[$sku];
            $shippedAt = in_array($status, ['shipped', 'delivered'], true) ? $orderedAt->copy()->addDay() : null;
            $deliveredAt = $status === 'delivered' ? $shippedAt->copy()->addDay() : null;
            $order = Order::create([
                'organization_id' => $organization->id, 'warehouse_id' => $warehouse->id, 'created_by' => $user->id,
                'order_number' => $number, 'customer_name' => $customer, 'status' => $status,
                'order_date' => $orderedAt, 'created_at' => $orderedAt, 'shipped_at' => $shippedAt, 'delivered_at' => $deliveredAt,
                'subtotal' => $product->price, 'total' => $product->price, 'currency' => $product->currency,
            ]);
            $item = $order->items()->create([
                'product_id' => $product->id, 'sku' => $sku, 'product_name' => $product->name, 'quantity' => 1,
                'unit_price' => $product->price, 'subtotal' => $product->price, 'total' => $product->price,
            ]);
            if ($shippedAt) {
                $shipment = $order->shipments()->create([
                    'organization_id' => $organization->id, 'warehouse_id' => $warehouse->id,
                    'carrier' => 'manual', 'status' => $status, 'shipped_at' => $shippedAt, 'delivered_at' => $deliveredAt,
                ]);
                $shipment->items()->create(['order_item_id' => $item->id, 'quantity' => 1]);
            }
            $orderedAt = $orderedAt->copy()->subDays(2);
        }
    }
}
