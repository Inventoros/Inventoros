<?php

namespace Tests\Feature\Api;

use App\Models\Auth\Organization;
use App\Models\Inventory\Product;
use App\Models\Inventory\ProductBatch;
use App\Models\Inventory\ProductCategory;
use App\Models\Inventory\ProductLocation;
use App\Models\Role;
use App\Models\System\SystemSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class BatchTrackingApiTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;

    protected Organization $organization;

    protected Product $product;

    protected function setUp(): void
    {
        parent::setUp();

        SystemSetting::set('installed', true, 'boolean');

        $this->organization = Organization::create([
            'name' => 'Test Organization',
            'email' => 'test@organization.com',
            'currency' => 'USD',
            'timezone' => 'UTC',
        ]);

        $category = ProductCategory::create([
            'organization_id' => $this->organization->id,
            'name' => 'Electronics',
            'slug' => 'electronics',
            'is_active' => true,
        ]);

        $location = ProductLocation::create([
            'organization_id' => $this->organization->id,
            'name' => 'Warehouse A',
            'code' => 'WH-A',
            'is_active' => true,
        ]);

        $this->admin = User::create([
            'name' => 'Admin User',
            'email' => 'admin@test.com',
            'password' => bcrypt('password'),
            'organization_id' => $this->organization->id,
            'role' => 'admin',
        ]);

        $adminRole = Role::firstOrCreate(
            ['slug' => 'system-administrator'],
            [
                'name' => 'Administrator',
                'is_system' => true,
                'permissions' => ['view_products', 'edit_products', 'manage_products'],
            ]
        );
        $this->admin->roles()->syncWithoutDetaching([$adminRole->id]);

        $this->product = Product::create([
            'organization_id' => $this->organization->id,
            'sku' => 'BATCH-PROD-001',
            'name' => 'Batch Tracked Product',
            'price' => 29.99,
            'currency' => 'USD',
            'stock' => 100,
            'min_stock' => 10,
            'is_active' => true,
            'tracking_type' => 'batch',
            'category_id' => $category->id,
            'location_id' => $location->id,
        ]);
    }

    public function test_can_create_batch_for_product(): void
    {
        Sanctum::actingAs($this->admin);

        $response = $this->postJson("/api/v1/products/{$this->product->id}/batches", [
            'batch_number' => 'BATCH-20260312-0001',
            'quantity' => 50,
            'manufactured_date' => '2026-03-01',
            'expiry_date' => '2027-03-01',
            'notes' => 'First batch',
        ]);

        $response->assertStatus(201)
            ->assertJsonPath('data.batch_number', 'BATCH-20260312-0001')
            ->assertJsonPath('data.quantity', 50)
            ->assertJsonPath('data.notes', 'First batch');

        $this->assertDatabaseHas('product_batches', [
            'product_id' => $this->product->id,
            'organization_id' => $this->organization->id,
            'batch_number' => 'BATCH-20260312-0001',
            'quantity' => 50,
        ]);
    }

    public function test_can_auto_generate_batch_number(): void
    {
        Sanctum::actingAs($this->admin);

        $response = $this->postJson("/api/v1/products/{$this->product->id}/batches", [
            'quantity' => 25,
        ]);

        $response->assertStatus(201);
        $batchNumber = $response->json('data.batch_number');
        $this->assertStringStartsWith('BATCH-', $batchNumber);
    }

    public function test_can_list_batches_for_product(): void
    {
        Sanctum::actingAs($this->admin);

        ProductBatch::create([
            'organization_id' => $this->organization->id,
            'product_id' => $this->product->id,
            'batch_number' => 'BATCH-001',
            'quantity' => 10,
        ]);

        ProductBatch::create([
            'organization_id' => $this->organization->id,
            'product_id' => $this->product->id,
            'batch_number' => 'BATCH-002',
            'quantity' => 20,
        ]);

        $response = $this->getJson("/api/v1/products/{$this->product->id}/batches");

        $response->assertStatus(200)
            ->assertJsonCount(2, 'data');
    }

    public function test_batch_list_caps_per_page_at_100(): void
    {
        Sanctum::actingAs($this->admin);

        ProductBatch::create([
            'organization_id' => $this->organization->id,
            'product_id' => $this->product->id,
            'batch_number' => 'BATCH-CAP',
            'quantity' => 1,
        ]);

        // A huge per_page must be clamped so one request can't load the whole
        // (one-row-per-unit) table into memory.
        $response = $this->getJson("/api/v1/products/{$this->product->id}/batches?per_page=100000");

        $response->assertStatus(200)
            ->assertJsonPath('meta.per_page', 100);
    }

    public function test_can_view_single_batch(): void
    {
        Sanctum::actingAs($this->admin);

        $batch = ProductBatch::create([
            'organization_id' => $this->organization->id,
            'product_id' => $this->product->id,
            'batch_number' => 'BATCH-SHOW-001',
            'quantity' => 30,
        ]);

        $response = $this->getJson("/api/v1/products/{$this->product->id}/batches/{$batch->id}");

        $response->assertStatus(200)
            ->assertJsonPath('data.batch_number', 'BATCH-SHOW-001')
            ->assertJsonPath('data.quantity', 30);
    }

    private function makeBatch(Product $product, string $number, int $quantity = 5): ProductBatch
    {
        return ProductBatch::withoutGlobalScopes()->create([
            'organization_id' => $product->organization_id,
            'product_id' => $product->id,
            'batch_number' => $number,
            'quantity' => $quantity,
        ]);
    }

    public function test_a_batch_can_be_renamed_and_its_notes_changed(): void
    {
        Sanctum::actingAs($this->admin);
        $batch = $this->makeBatch($this->product, 'LOT-1', 7);

        $this->putJson("/api/v1/products/{$this->product->id}/batches/{$batch->id}", [
            'batch_number' => 'LOT-1-B',
            'notes' => 'Relabelled',
            // Quantity moves with stock, not with an edit.
            'quantity' => 999,
        ])->assertOk()
            ->assertJsonPath('data.batch_number', 'LOT-1-B')
            ->assertJsonPath('data.notes', 'Relabelled')
            ->assertJsonPath('data.quantity', 7);

        $this->assertSame(['LOT-1-B', 7, 'Relabelled'], [$batch->fresh()->batch_number, $batch->fresh()->quantity, $batch->fresh()->notes]);
    }

    public function test_a_batch_keeps_its_own_number_when_it_is_sent_again(): void
    {
        Sanctum::actingAs($this->admin);
        $batch = $this->makeBatch($this->product, 'LOT-1');

        $this->putJson("/api/v1/products/{$this->product->id}/batches/{$batch->id}", ['batch_number' => 'LOT-1', 'notes' => 'Checked'])
            ->assertOk()
            ->assertJsonPath('data.batch_number', 'LOT-1');
    }

    public function test_a_rename_to_a_number_the_product_already_has_is_refused(): void
    {
        Sanctum::actingAs($this->admin);
        $this->makeBatch($this->product, 'LOT-1');
        $batch = $this->makeBatch($this->product, 'LOT-2');

        $this->putJson("/api/v1/products/{$this->product->id}/batches/{$batch->id}", ['batch_number' => 'LOT-1'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('batch_number');

        $this->assertSame('LOT-2', $batch->fresh()->batch_number);
    }

    public function test_a_rename_may_use_a_number_another_product_has(): void
    {
        Sanctum::actingAs($this->admin);
        $other = Product::create([
            'organization_id' => $this->organization->id, 'sku' => 'BATCH-PROD-002', 'name' => 'Other',
            'price' => 1, 'stock' => 0, 'min_stock' => 0, 'tracking_type' => 'batch',
        ]);
        $this->makeBatch($other, 'LOT-1');
        $batch = $this->makeBatch($this->product, 'LOT-2');

        $this->putJson("/api/v1/products/{$this->product->id}/batches/{$batch->id}", ['batch_number' => 'LOT-1'])
            ->assertOk();
    }

    public function test_a_rename_that_loses_a_race_is_refused_not_a_server_error(): void
    {
        Sanctum::actingAs($this->admin);
        $batch = $this->makeBatch($this->product, 'LOT-2');

        // A concurrent request takes the number after validation passed.
        ProductBatch::updating(function (ProductBatch $updating) {
            ProductBatch::withoutEvents(fn () => $this->makeBatch($this->product, (string) $updating->batch_number));
        });

        $this->putJson("/api/v1/products/{$this->product->id}/batches/{$batch->id}", ['batch_number' => 'LOT-9'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('batch_number');
    }

    public function test_a_batch_number_cannot_be_blanked(): void
    {
        Sanctum::actingAs($this->admin);
        $batch = $this->makeBatch($this->product, 'LOT-1');

        $this->putJson("/api/v1/products/{$this->product->id}/batches/{$batch->id}", ['batch_number' => ''])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('batch_number');
    }

    public function test_a_batch_of_another_product_or_organization_cannot_be_renamed(): void
    {
        Sanctum::actingAs($this->admin);
        $other = Product::create([
            'organization_id' => $this->organization->id, 'sku' => 'BATCH-PROD-003', 'name' => 'Other',
            'price' => 1, 'stock' => 0, 'min_stock' => 0, 'tracking_type' => 'batch',
        ]);
        $foreignBatch = $this->makeBatch($other, 'LOT-1');

        $this->putJson("/api/v1/products/{$this->product->id}/batches/{$foreignBatch->id}", ['batch_number' => 'LOT-X'])
            ->assertNotFound();

        $otherOrg = Organization::create(['name' => 'Other Org', 'email' => 'other@org.com']);
        $foreignProduct = Product::create([
            'organization_id' => $otherOrg->id, 'sku' => 'OTHER-BATCH-002', 'name' => 'Foreign',
            'price' => 1, 'stock' => 0, 'min_stock' => 0, 'tracking_type' => 'batch',
        ]);
        $foreignOrgBatch = $this->makeBatch($foreignProduct, 'LOT-1');

        $this->putJson("/api/v1/products/{$foreignProduct->id}/batches/{$foreignOrgBatch->id}", ['batch_number' => 'LOT-X'])
            ->assertNotFound();

        $this->assertSame(['LOT-1', 'LOT-1'], [$foreignBatch->fresh()->batch_number, ProductBatch::withoutGlobalScopes()->find($foreignOrgBatch->id)->batch_number]);
    }

    public function test_renaming_needs_edit_products(): void
    {
        $viewer = User::create([
            'name' => 'Viewer', 'email' => 'viewer@test.com', 'password' => bcrypt('password'),
            'organization_id' => $this->organization->id, 'role' => 'member',
        ]);
        $role = Role::firstOrCreate(['slug' => 'viewer-only'], ['name' => 'Viewer only', 'permissions' => ['view_products']]);
        $viewer->roles()->syncWithoutDetaching([$role->id]);
        $batch = $this->makeBatch($this->product, 'LOT-1');

        Sanctum::actingAs($viewer);

        $this->putJson("/api/v1/products/{$this->product->id}/batches/{$batch->id}", ['batch_number' => 'LOT-X'])
            ->assertForbidden();
        $this->assertSame('LOT-1', $batch->fresh()->batch_number);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function locales(): array
    {
        return array_combine(
            ['ar', 'de', 'es', 'fr', 'it', 'ja', 'ko', 'nl', 'pl', 'pt-BR', 'ru', 'tr', 'zh-CN'],
            array_map(fn (string $l) => [$l], ['ar', 'de', 'es', 'fr', 'it', 'ja', 'ko', 'nl', 'pl', 'pt-BR', 'ru', 'tr', 'zh-CN']),
        );
    }

    #[DataProvider('locales')]
    public function test_a_duplicate_batch_number_is_named_in_the_users_language(string $locale): void
    {
        $label = trans('validation.attributes.batch_number', [], $locale);
        $this->assertNotSame('validation.attributes.batch_number', $label, $locale);
        $this->assertNotSame('batch number', $label, $locale);

        $this->admin->forceFill(['notification_preferences' => ['preferences' => ['language' => $locale]]])->save();
        Sanctum::actingAs($this->admin);
        $this->makeBatch($this->product, 'LOT-1');
        $batch = $this->makeBatch($this->product, 'LOT-2');

        $this->postJson("/api/v1/products/{$this->product->id}/batches", ['batch_number' => 'LOT-1', 'quantity' => 1])
            ->assertUnprocessable()
            ->assertJsonPath('errors.batch_number.0', trans('validation.unique', ['attribute' => $label], $locale));

        // The race path builds its message by hand; it names the field the same way.
        ProductBatch::updating(function (ProductBatch $updating) {
            ProductBatch::withoutEvents(fn () => $this->makeBatch($this->product, (string) $updating->batch_number));
        });

        $this->putJson("/api/v1/products/{$this->product->id}/batches/{$batch->id}", ['batch_number' => 'LOT-9'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.batch_number.0', trans('validation.unique', ['attribute' => $label], $locale));
    }

    public function test_cannot_create_batch_for_non_batch_tracked_product(): void
    {
        Sanctum::actingAs($this->admin);

        $nonBatchProduct = Product::create([
            'organization_id' => $this->organization->id,
            'sku' => 'NONE-PROD-001',
            'name' => 'Non-Tracked Product',
            'price' => 10.00,
            'stock' => 50,
            'min_stock' => 5,
            'tracking_type' => 'none',
        ]);

        $response = $this->postJson("/api/v1/products/{$nonBatchProduct->id}/batches", [
            'quantity' => 10,
        ]);

        $response->assertStatus(422);
    }

    public function test_cannot_access_batch_from_different_organization(): void
    {
        Sanctum::actingAs($this->admin);

        $otherOrg = Organization::create([
            'name' => 'Other Org',
            'email' => 'other@org.com',
        ]);

        $otherProduct = Product::create([
            'organization_id' => $otherOrg->id,
            'sku' => 'OTHER-BATCH-001',
            'name' => 'Other Batch Product',
            'price' => 10.00,
            'stock' => 50,
            'min_stock' => 5,
            'tracking_type' => 'batch',
        ]);

        $response = $this->getJson("/api/v1/products/{$otherProduct->id}/batches");

        $response->assertStatus(404);
    }
}
