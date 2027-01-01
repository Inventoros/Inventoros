<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Models\Inventory\ProductVariant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Api\Concerns\BuildsApiFixtures;
use Tests\TestCase;

/**
 * variants_count is only sent for a product with variants, so a list of
 * products without them must not count variants row by row.
 */
class ProductVariantCountApiTest extends TestCase
{
    use BuildsApiFixtures;
    use RefreshDatabase;

    public function test_a_product_list_without_variants_does_not_count_them_per_row(): void
    {
        $this->markInstalled();
        $org = $this->makeOrganization();
        $admin = $this->makeAdmin($org);
        foreach (range(1, 3) as $n) {
            $this->makeProduct($org, ['sku' => "PLAIN-{$n}", 'has_variants' => false]);
        }
        Sanctum::actingAs($admin, ['*']);

        DB::enableQueryLog();
        $response = $this->getJson('/api/v1/products')->assertOk();
        $counts = collect(DB::getQueryLog())->filter(fn (array $q) => str_contains($q['query'], 'count(*)') && str_contains($q['query'], 'product_variants'));

        $this->assertCount(3, $response->json('data'));
        $this->assertArrayNotHasKey('variants_count', $response->json('data.0'));
        $this->assertCount(0, $counts);

        $product = $this->makeProduct($org, ['sku' => 'OPTS', 'has_variants' => true]);
        foreach (['A', 'B'] as $title) {
            ProductVariant::create([
                'product_id' => $product->id, 'organization_id' => $org->id, 'sku' => "OPTS-{$title}", 'title' => $title,
                'option_values' => ['x' => $title], 'stock' => 1, 'min_stock' => 0, 'is_active' => true, 'position' => 0,
            ]);
        }
        $this->getJson("/api/v1/products/{$product->id}")->assertOk()->assertJsonPath('data.variants_count', 2);
    }
}
