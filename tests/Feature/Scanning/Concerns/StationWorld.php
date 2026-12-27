<?php

declare(strict_types=1);

namespace Tests\Feature\Scanning\Concerns;

use App\Domains\Approvals\Support\ApprovalSettings;
use App\Domains\Catalog\Models\Product;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Role;
use App\Domains\Organizations\Models\User;
use App\Domains\Platform\Models\SystemSetting;
use App\Domains\Purchasing\Models\PurchaseOrder;
use App\Domains\Purchasing\Models\Supplier;
use App\Domains\Purchasing\Services\PurchaseOrderService;
use App\Domains\Sales\Models\Order;
use App\Domains\Sales\Services\OrderService;
use App\Domains\Scanning\Support\StationPermissions;
use App\Domains\Stock\Models\ProductLocation;
use App\Domains\Stock\Models\ProductLocationStock;
use App\Domains\Stock\Models\StockAudit;
use App\Domains\Stock\Models\Warehouse;
use App\Domains\Stock\Services\StockAuditService;
use App\Domains\Stock\Services\WarehouseAccessService;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;

/**
 * A small warehouse for the scan station tests: two warehouses with two bins
 * each, a product binned in the first, and helpers to drive the station's
 * endpoints the way the browser does.
 *
 * Members get their permissions only from the custom roles worker() gives
 * them, so a test controls exactly which core permissions a user holds.
 */
trait StationWorld
{
    protected Organization $organization;

    protected User $admin;

    protected User $member;

    protected Warehouse $main;

    protected Warehouse $annex;

    protected ProductLocation $binA;

    protected ProductLocation $binB;

    protected ProductLocation $annexBin;

    protected Product $bolt;

    protected int $clientSeq = 0;

    protected function setUpWorld(): void
    {
        SystemSetting::set('installed', true, 'boolean');
        Mail::fake();
        Notification::fake();

        $this->organization = $this->makeOrganization('Acme');
        $this->admin = $this->makeUser($this->organization, 'admin');
        $this->member = $this->makeUser($this->organization, 'member');

        $this->main = Warehouse::create(['organization_id' => $this->organization->id, 'name' => 'Main', 'code' => 'MAIN-'.bin2hex(random_bytes(2)), 'is_active' => true]);
        $this->annex = Warehouse::create(['organization_id' => $this->organization->id, 'name' => 'Annex', 'code' => 'ANX-'.bin2hex(random_bytes(2)), 'is_active' => true]);

        $this->binA = $this->location('A-01', $this->main);
        $this->binB = $this->location('A-02', $this->main);
        $this->annexBin = $this->location('X-01', $this->annex);

        $this->bolt = $this->product('BOLT-1', 'Hex bolt', 10, $this->binA, '0123456789012');
    }

    protected function makeOrganization(string $name): Organization
    {
        return Organization::create([
            'name' => $name,
            'email' => strtolower($name).'-'.bin2hex(random_bytes(4)).'@example.com',
            'currency' => 'USD',
            'timezone' => 'UTC',
        ]);
    }

    protected function makeUser(Organization $organization, string $role): User
    {
        $n = bin2hex(random_bytes(4));

        return User::create([
            'name' => ucfirst($role).' '.$n,
            'email' => "{$role}-{$n}@example.com",
            'password' => bcrypt('password'),
            'organization_id' => $organization->id,
            'role' => $role,
        ]);
    }

    protected function location(string $code, ?Warehouse $warehouse = null, ?Organization $organization = null): ProductLocation
    {
        return ProductLocation::create([
            'organization_id' => ($organization ?? $this->organization)->id,
            'name' => 'Bin '.$code,
            'code' => $code,
            'warehouse_id' => $warehouse?->id,
            'is_active' => true,
        ]);
    }

    protected function product(string $sku, string $name, int $stock, ?ProductLocation $location = null, ?string $barcode = null, ?Organization $organization = null): Product
    {
        $product = Product::create([
            'organization_id' => ($organization ?? $this->organization)->id,
            'sku' => $sku,
            'barcode' => $barcode,
            'name' => $name,
            'price' => 4,
            'purchase_price' => 2,
            'currency' => 'USD',
            'stock' => $stock,
            'min_stock' => 0,
            'is_active' => true,
            'location_id' => $location?->id,
        ]);

        if ($location !== null && $stock > 0) {
            ProductLocationStock::create([
                'organization_id' => $product->organization_id,
                'product_id' => $product->id,
                'location_id' => $location->id,
                'quantity' => $stock,
            ]);
        }

        return $product;
    }

    /**
     * A member holding exactly these permissions (through a custom role).
     *
     * @param  array<int, string>  $permissions
     */
    protected function worker(array $permissions, ?Organization $organization = null): User
    {
        $organization ??= $this->organization;
        $user = $this->makeUser($organization, 'member');
        $role = Role::create([
            'slug' => 'worker-'.bin2hex(random_bytes(3)),
            'name' => 'Worker',
            'is_system' => false,
            'organization_id' => $organization->id,
            'permissions' => $permissions,
        ]);
        $user->roles()->syncWithoutDetaching([$role->id]);

        return $user->fresh();
    }

    /**
     * A member allowed one workflow: the core permissions it needs, plus
     * view_products (the station page's own permission).
     *
     * @param  array<int, string>  $extra
     */
    protected function workerFor(string $workflow, array $extra = []): User
    {
        return $this->worker(array_values(array_unique([
            'view_products', ...StationPermissions::WORKFLOWS[$workflow], ...$extra,
        ])));
    }

    protected function restrictTo(User $user, Warehouse $warehouse): User
    {
        $user->warehouses()->syncWithoutDetaching([$warehouse->id]);
        app(WarehouseAccessService::class)->setOrganizationRestrictsToAssigned($this->organization->id, true);

        return $user->fresh();
    }

    /**
     * @param  array<string, mixed>  $settings
     */
    protected function approvals(array $settings): void
    {
        $organization = $this->organization->fresh();
        $organization->settings = array_merge((array) ($organization->settings ?? []), [
            ApprovalSettings::KEY => $settings,
        ]);
        $organization->save();
        $this->organization = $organization;
    }

    /**
     * @param  array<int, array{0: Product, 1: int}>  $lines
     */
    protected function sentPurchaseOrder(array $lines): PurchaseOrder
    {
        $supplier = Supplier::create(['organization_id' => $this->organization->id, 'name' => 'Bolt Supply', 'email' => 'po@bolt.test', 'is_active' => true]);

        $po = app(PurchaseOrderService::class)->create($this->organization->id, $this->admin, [
            'supplier_id' => $supplier->id,
            'order_date' => now()->toDateString(),
            'currency' => 'USD',
            'items' => array_map(fn (array $line) => [
                'product_id' => $line[0]->id,
                'quantity' => $line[1],
                'unit_cost' => 2,
            ], $lines),
        ]);

        $po->forceFill(['status' => PurchaseOrder::STATUS_SENT, 'sent_at' => now()])->save();

        return $po->fresh('items');
    }

    /**
     * @param  array<int, array{0: Product, 1: int}>  $lines
     * @param  array<string, mixed>  $extra
     */
    protected function order(array $lines, array $extra = []): Order
    {
        $this->actingAs($this->admin);
        $order = app(OrderService::class)->create(array_merge([
            'customer_name' => 'Buyer',
            'status' => 'pending',
            'order_date' => now()->toDateString(),
            'items' => array_map(fn (array $line) => ['product_id' => $line[0]->id, 'quantity' => $line[1], 'unit_price' => 10], $lines),
        ], $extra), $this->admin);
        $this->app['auth']->forgetGuards();

        return $order->load('items');
    }

    /**
     * @param  array<int, int>  $productIds
     */
    protected function auditInProgress(array $productIds, ?ProductLocation $location = null, ?Warehouse $warehouse = null): StockAudit
    {
        $audits = app(StockAuditService::class);
        $audit = $audits->create($this->organization->id, $this->admin, [
            'name' => 'Cycle count',
            'audit_type' => 'cycle',
            'warehouse_id' => $warehouse?->id,
            'warehouse_location_id' => $location?->id,
            'product_ids' => $productIds,
        ]);

        return $audits->start($audit, $this->admin)->fresh();
    }

    // ---------- driving the station ----------

    protected function openSession(User $user, string $workflow, ?string $type = null, ?int $id = null): TestResponse
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs($user)->postJson('/scan/sessions', array_filter([
            'workflow' => $workflow,
            'document_type' => $type,
            'document_id' => $id,
        ], fn ($v) => $v !== null));
    }

    protected function sessionId(User $user, string $workflow, ?string $type = null, ?int $id = null): int
    {
        return (int) $this->openSession($user, $workflow, $type, $id)->assertOk()->json('session.id');
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    protected function scan(User $user, int $sessionId, array $payload, ?string $clientId = null): TestResponse
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs($user)->postJson("/scan/sessions/{$sessionId}/scans", array_merge([
            'client_id' => $clientId ?? 'c'.(++$this->clientSeq).bin2hex(random_bytes(4)),
        ], $payload));
    }

    protected function undo(User $user, int $scanId, ?string $clientId = null): TestResponse
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs($user)->postJson("/scan/scans/{$scanId}/undo", [
            'client_id' => $clientId ?? 'u'.(++$this->clientSeq).bin2hex(random_bytes(4)),
        ]);
    }

    protected function complete(User $user, int $sessionId): TestResponse
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs($user)->postJson("/scan/sessions/{$sessionId}/complete");
    }

    protected function cancel(User $user, int $sessionId): TestResponse
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs($user)->postJson("/scan/sessions/{$sessionId}/cancel");
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    protected function resolveCode(User $user, string $code, array $extra = []): TestResponse
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs($user)->postJson('/scan/resolve', array_merge(['code' => $code], $extra));
    }

    protected function binQuantity(Product $product, ProductLocation $location): int
    {
        return (int) (ProductLocationStock::query()
            ->where('product_id', $product->id)
            ->where('location_id', $location->id)
            ->value('quantity') ?? 0);
    }
}
