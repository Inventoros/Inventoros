<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Making product_location_stocks.quantity unsigned failed on MySQL and
 * MariaDB when an install held a negative bin, which stopped the upgrade.
 * There, negative bins are now set to 0 first, and each one is logged so it
 * can be recounted by hand. SQLite and PostgreSQL have no unsigned integers:
 * the migration changes nothing there, so their bins are left as they are.
 *
 * On MySQL and MariaDB the ALTER TABLE in down() and up() commits the test's
 * transaction, so rows made here would outlive the test. Every row gets a
 * name of its own and is deleted in tearDown().
 */
final class UnsignedBinQuantityMigrationTest extends TestCase
{
    use RefreshDatabase;

    private const MIGRATION = 'migrations/2026_07_26_000002_make_product_location_stocks_quantity_unsigned.php';

    /** @var array<string, list<int>> Rows this test made, by table, in delete order. */
    private array $created = ['product_location_stocks' => [], 'products' => [], 'product_locations' => [], 'organizations' => []];

    protected function tearDown(): void
    {
        foreach ($this->created as $table => $ids) {
            if ($ids !== []) {
                DB::table($table)->whereIn('id', $ids)->delete();
            }
        }

        parent::tearDown();
    }

    private function insert(string $table, array $row): int
    {
        $id = DB::table($table)->insertGetId($row + ['created_at' => now(), 'updated_at' => now()]);
        $this->created[$table][] = $id;

        return $id;
    }

    /**
     * A product at a location in an organization of its own. Plain inserts:
     * the organization observer would add rows this test does not track.
     *
     * @return array{organization: int, product: int, location: int}
     */
    private function bin(string $label): array
    {
        $unique = $label.'-'.bin2hex(random_bytes(4));
        $organization = $this->insert('organizations', ['name' => "Bins {$unique}", 'slug' => strtolower("bins-{$unique}"), 'is_active' => true]);
        $product = $this->insert('products', [
            'organization_id' => $organization, 'sku' => $unique, 'name' => $unique, 'price' => 10,
            'stock' => 0, 'min_stock' => 0, 'is_active' => true,
        ]);
        $location = $this->insert('product_locations', ['organization_id' => $organization, 'name' => "Shelf {$unique}", 'code' => $unique]);

        return ['organization' => $organization, 'product' => $product, 'location' => $location];
    }

    private function stock(array $bin, int $quantity): int
    {
        return $this->insert('product_location_stocks', [
            'organization_id' => $bin['organization'], 'product_id' => $bin['product'], 'location_id' => $bin['location'],
            'quantity' => $quantity,
        ]);
    }

    private function unsignedColumns(): bool
    {
        return in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true);
    }

    public function test_negative_bins_are_set_to_zero_and_logged_one_by_one(): void
    {
        $negative = $this->bin('NEG');
        $positive = $this->bin('POS');
        $migration = require database_path(self::MIGRATION);

        // As before this migration: the column still takes negative values.
        $migration->down();
        $negativeId = $this->stock($negative, -2);
        $positiveId = $this->stock($positive, 5);

        Log::spy();

        $migration->up();

        $quantity = fn (int $id) => (int) DB::table('product_location_stocks')->where('id', $id)->value('quantity');
        $this->assertSame(5, $quantity($positiveId));

        if (! $this->unsignedColumns()) {
            $this->assertSame(-2, $quantity($negativeId));
            Log::shouldNotHaveReceived('warning');

            return;
        }

        $this->assertSame(0, $quantity($negativeId));
        Log::shouldHaveReceived('warning')->once()->withArgs(function (string $message, array $context) use ($negative, $negativeId): bool {
            return str_contains($message, 'recount')
                && $context === [
                    'product_location_stock_id' => $negativeId,
                    'organization_id' => $negative['organization'],
                    'product_id' => $negative['product'],
                    'location_id' => $negative['location'],
                    'old_quantity' => -2,
                ];
        });
    }

    public function test_the_clamp_sets_each_negative_bin_to_zero_and_logs_it_on_any_driver(): void
    {
        // The MySQL path above runs only in the MySQL job; the clamp itself
        // is plain queries and is checked everywhere. The column is taken
        // back to signed first, since MySQL refuses a negative value in an
        // unsigned column.
        $migration = require database_path(self::MIGRATION);
        $migration->down();
        $first = $this->bin('A');
        $second = $this->bin('B');
        $kept = $this->bin('C');
        $firstId = $this->stock($first, -2);
        $secondId = $this->stock($second, -7);
        $keptId = $this->stock($kept, 4);

        Log::spy();

        (new \ReflectionMethod($migration, 'clampNegativeBins'))->invoke($migration);

        $quantity = fn (int $id) => (int) DB::table('product_location_stocks')->where('id', $id)->value('quantity');
        $this->assertSame([0, 0, 4], [$quantity($firstId), $quantity($secondId), $quantity($keptId)]);

        Log::shouldHaveReceived('warning')->twice();
        Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context): bool => $context['product_location_stock_id'] === $secondId
            && $context['product_id'] === $second['product']
            && $context['location_id'] === $second['location']
            && $context['old_quantity'] === -7);

        $migration->up();
    }

    public function test_without_negative_bins_nothing_is_logged(): void
    {
        $migration = require database_path(self::MIGRATION);
        $migration->down();
        $this->stock($this->bin('POS'), 3);

        Log::spy();

        $migration->up();

        Log::shouldNotHaveReceived('warning');
        $this->assertTrue(Schema::hasColumn('product_location_stocks', 'quantity'));
    }
}
