<?php

declare(strict_types=1);

namespace Tests\Feature\Stock;

use App\Domains\Catalog\Models\Product;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\User;
use App\Domains\Platform\Models\SystemSetting;
use App\Domains\Stock\Models\ProductBatch;
use App\Domains\Stock\Support\BatchNumberUniqueIndex;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * A batch number names one lot of one product: (organization, product,
 * batch_number) is unique. The same number on another product is allowed,
 * since inter-company transfers and supplier lot codes share numbers across
 * products. Generated numbers follow the per-day sequence numerically.
 */
final class BatchNumberSequenceTest extends TestCase
{
    use RefreshDatabase;

    private const MIGRATION = 'database/migrations/2026_12_29_000001_add_unique_batch_number_per_product.php';

    private Organization $organization;

    private User $admin;

    private Product $milk;

    private Product $cream;

    /**
     * Whether this test changed the schema. MySQL commits DDL at once, so
     * the transaction RefreshDatabase opened no longer protects the rows the
     * test wrote; the next test then migrates a fresh database.
     */
    private bool $changedSchema = false;

    protected function setUp(): void
    {
        parent::setUp();
        SystemSetting::set('installed', true, 'boolean');

        $this->organization = Organization::factory()->create();
        $this->admin = User::factory()->admin()->forOrganization($this->organization->id)->create();
        $this->milk = $this->product('MILK');
        $this->cream = $this->product('CREAM');
    }

    protected function tearDown(): void
    {
        if ($this->changedSchema) {
            RefreshDatabaseState::$migrated = false;
        }

        parent::tearDown();
    }

    public function test_the_generator_finds_the_numeric_maximum_past_9999(): void
    {
        $prefix = 'BATCH-'.now()->format('Ymd').'-';
        $this->batch($this->milk, $prefix.'9999');
        $this->batch($this->milk, $prefix.'10000');

        $this->assertSame($prefix.'10001', ProductBatch::generateBatchNumber($this->organization->id));
    }

    /**
     * A typed number can start with the day's prefix and end in something
     * other than the counter. Generation must keep working past it for the
     * rest of the day, on every product.
     */
    public function test_a_typed_number_with_the_day_prefix_does_not_stop_generation(): void
    {
        $prefix = 'BATCH-'.now()->format('Ymd').'-';
        Sanctum::actingAs($this->admin);

        $this->postJson("/api/v1/products/{$this->milk->id}/batches", ['quantity' => 1])->assertCreated()
            ->assertJsonPath('data.batch_number', $prefix.'0001');
        $this->postJson("/api/v1/products/{$this->milk->id}/batches", ['batch_number' => $prefix.'0003-B', 'quantity' => 1])->assertCreated();
        $this->postJson("/api/v1/products/{$this->cream->id}/batches", ['batch_number' => $prefix.'ABCD', 'quantity' => 1])->assertCreated();
        $this->postJson("/api/v1/products/{$this->cream->id}/batches", ['batch_number' => $prefix.'0007X', 'quantity' => 1])->assertCreated();

        $this->postJson("/api/v1/products/{$this->milk->id}/batches", ['quantity' => 1])->assertCreated()
            ->assertJsonPath('data.batch_number', $prefix.'0002');
        $this->postJson("/api/v1/products/{$this->milk->id}/batches", ['quantity' => 1])->assertCreated()
            ->assertJsonPath('data.batch_number', $prefix.'0003');
        $this->postJson("/api/v1/products/{$this->cream->id}/batches", ['quantity' => 1])->assertCreated()
            ->assertJsonPath('data.batch_number', $prefix.'0004');
    }

    public function test_a_duplicate_number_on_the_same_product_is_refused_by_the_database(): void
    {
        $this->batch($this->milk, 'L1');

        $this->expectException(UniqueConstraintViolationException::class);

        $this->batch($this->milk, 'L1');
    }

    public function test_the_same_number_on_another_product_is_allowed(): void
    {
        $this->batch($this->milk, 'L1');
        $this->batch($this->cream, 'L1');

        $this->assertSame(2, ProductBatch::where('batch_number', 'L1')->count());
    }

    public function test_the_api_refuses_a_number_the_product_already_has(): void
    {
        Sanctum::actingAs($this->admin);

        $this->postJson("/api/v1/products/{$this->milk->id}/batches", ['batch_number' => 'L1', 'quantity' => 1])->assertCreated();
        $this->postJson("/api/v1/products/{$this->milk->id}/batches", ['batch_number' => 'L1', 'quantity' => 2])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('batch_number');

        // Another product may use the same lot number.
        $this->postJson("/api/v1/products/{$this->cream->id}/batches", ['batch_number' => 'L1', 'quantity' => 3])->assertCreated();

        $this->assertSame(1, ProductBatch::where('product_id', $this->milk->id)->count());
        $this->assertSame(1, ProductBatch::where('product_id', $this->cream->id)->count());
    }

    public function test_the_in_app_endpoint_refuses_a_number_the_product_already_has(): void
    {
        $this->batch($this->milk, 'L1');

        $this->actingAs($this->admin)
            ->postJson(route('products.batches.store', $this->milk), ['batch_number' => 'L1', 'quantity' => 2])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('batch_number');
    }

    public function test_the_api_retries_a_generated_number_that_was_taken_meanwhile(): void
    {
        Sanctum::actingAs($this->admin);

        // A twin with the same generated number lands first, as a concurrent
        // request would; the store must roll back and take the next number.
        $collided = false;
        ProductBatch::creating(function (ProductBatch $batch) use (&$collided) {
            if ($collided) {
                return;
            }
            $collided = true;
            ProductBatch::withoutEvents(fn () => ProductBatch::create($batch->getAttributes()));
        });

        $this->postJson("/api/v1/products/{$this->milk->id}/batches", ['quantity' => 4])->assertCreated()
            ->assertJsonPath('data.batch_number', 'BATCH-'.now()->format('Ymd').'-0001');

        $this->assertTrue($collided, 'Expected the injected twin to force a unique collision.');
        $this->assertSame(1, ProductBatch::where('product_id', $this->milk->id)->count());
    }

    public function test_the_migration_skips_the_index_and_names_existing_duplicates(): void
    {
        $this->dropIndex();
        $first = $this->batch($this->milk, 'DUP-1');
        $second = $this->batch($this->milk, 'DUP-1');
        $this->batch($this->cream, 'DUP-1');
        $this->batch($this->cream, 'OK-1');

        Log::spy();

        (require base_path(self::MIGRATION))->up();

        $this->assertFalse(BatchNumberUniqueIndex::exists());
        Log::shouldHaveReceived('warning')->once()->withArgs(function (string $message, array $context) use ($first, $second): bool {
            // The operator can find the rows to rename from the message alone.
            return str_contains($message, 'DUP-1')
                && str_contains($message, 'MILK')
                && str_contains($message, "batch ids {$first->id}, {$second->id}")
                && str_contains($message, '/api/v1/products/{product}/batches/{batch}')
                && $context['duplicates'] === [[
                    'organization_id' => $this->organization->id,
                    'product_id' => $this->milk->id,
                    'sku' => 'MILK',
                    'batch_number' => 'DUP-1',
                    'count' => 2,
                    'batch_ids' => [$first->id, $second->id],
                ]];
        });

        // Nothing was renamed.
        $this->assertSame(3, ProductBatch::where('batch_number', 'DUP-1')->count());
    }

    public function test_the_migration_adds_the_index_when_there_are_no_duplicates(): void
    {
        $this->dropIndex();
        $this->batch($this->milk, 'L1');
        $this->batch($this->cream, 'L1');

        (require base_path(self::MIGRATION))->up();

        $this->assertTrue(BatchNumberUniqueIndex::exists());
    }

    public function test_the_command_lists_duplicates_and_fails_until_they_are_renamed(): void
    {
        $this->dropIndex();
        $first = $this->batch($this->milk, 'DUP-1');
        $second = $this->batch($this->milk, 'DUP-1');

        $this->artisan('inventoros:batches:ensure-unique-index')
            ->expectsOutputToContain("product {$this->milk->id} (SKU MILK): batch number \"DUP-1\" is used by 2 batches: batch ids {$first->id}, {$second->id}")
            ->assertFailed();
        $this->assertFalse(BatchNumberUniqueIndex::exists());

        // Renamed through the API, as docs/features/tracked-stock.md says.
        Sanctum::actingAs($this->admin);
        $this->putJson("/api/v1/products/{$this->milk->id}/batches/{$second->id}", ['batch_number' => 'DUP-1-B'])->assertOk();

        $this->artisan('inventoros:batches:ensure-unique-index')->assertSuccessful();
        $this->assertTrue(BatchNumberUniqueIndex::exists());

        // Running it again changes nothing.
        $this->artisan('inventoros:batches:ensure-unique-index')
            ->expectsOutputToContain('already')
            ->assertSuccessful();
    }

    private function dropIndex(): void
    {
        $this->changedSchema = true;

        Schema::table('product_batches', fn ($table) => $table->dropUnique(BatchNumberUniqueIndex::NAME));
        $this->assertFalse(BatchNumberUniqueIndex::exists());
    }

    private function product(string $sku): Product
    {
        return Product::factory()->create([
            'organization_id' => $this->organization->id,
            'sku' => $sku,
            'stock' => 0,
            'min_stock' => 0,
            'tracking_type' => 'batch',
        ]);
    }

    private function batch(Product $product, string $number): ProductBatch
    {
        return ProductBatch::withoutGlobalScopes()->create([
            'organization_id' => $product->organization_id,
            'product_id' => $product->id,
            'batch_number' => $number,
            'quantity' => 1,
        ]);
    }
}
