<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domains\Catalog\Imports\ProductsImport;
use App\Domains\Catalog\Models\Product;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\User;
use App\Domains\Platform\Models\SystemSetting;
use App\Jobs\ProcessProductImportJob;
use Error;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Maatwebsite\Excel\Excel as Format;
use Tests\TestCase;

/**
 * A queued product import stopped partway (the worker's timeout kills it)
 * is retried. The retry carries on after the last chunk it saved instead of
 * going through the whole file again.
 */
final class ProductImportResumeTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    private User $admin;

    /** @var array<int, array<string, mixed>> */
    private array $finished = [];

    private bool $resumed = false;

    protected function setUp(): void
    {
        parent::setUp();

        SystemSetting::set('installed', true, 'boolean');
        Storage::fake('imports');

        $this->org = Organization::create(['name' => 'Org', 'email' => 'o@org.com', 'currency' => 'USD', 'timezone' => 'UTC']);
        $this->admin = User::create([
            'name' => 'Admin', 'email' => 'admin@org.com', 'password' => bcrypt('x'),
            'organization_id' => $this->org->id, 'role' => 'admin',
        ]);

        add_action('import_finished', function (string $type, int $organizationId, $user, array $result): void {
            $this->finished[] = $result;
        });
    }

    public function test_a_retried_import_carries_on_after_the_last_saved_chunk(): void
    {
        // 1,200 rows: row 10 has a bad price, row 1100 repeats the SKU of
        // row 20, and the first attempt stops while saving row 800.
        $lines = ['sku,name,price,stock'];
        for ($row = 2; $row <= 1201; $row++) {
            $sku = $row === 1100 ? 'P-20' : "P-{$row}";
            $price = $row === 10 ? 'abc' : '1';
            $lines[] = "{$sku},Product-{$row},{$price},0";
        }
        Storage::disk('imports')->put('imports/1/products.csv', implode("\n", $lines)."\n");
        $job = new ProcessProductImportJob($this->org->id, $this->admin->id, 'imports', 'imports/1/products.csv', Format::CSV);

        $saves = 0;
        Product::saving(function (Product $product) use (&$saves): void {
            $saves++;
            if ($product->sku === 'P-800' && ! $this->resumed) {
                throw new Error('The worker was stopped.');
            }
        });

        try {
            $job->handle();
            $this->fail('The first attempt should have stopped.');
        } catch (Error $e) {
            $this->assertSame('The worker was stopped.', $e->getMessage());
        }
        // The first chunk (rows 2-501) was saved; the second was rolled back.
        $this->assertSame(499, Product::count());
        $this->assertTrue(Storage::disk('imports')->exists('imports/1/products.csv'));

        $this->resumed = true;
        $saves = 0;
        $job->handle();

        $stats = $this->finished[0]['stats'];
        $this->assertSame(1198, $stats['imported']);
        $this->assertSame(0, $stats['updated']);
        $this->assertSame([10], array_column($stats['errors'], 'row'));
        $this->assertSame([1100], array_column($stats['warnings'], 'row'));
        $this->assertSame(1198, Product::count());
        // Only rows 502 onwards were saved again.
        $this->assertLessThanOrEqual(2 * 699, $saves);
        $this->assertSame([], Storage::disk('imports')->allFiles());
    }

    public function test_a_progress_record_it_cannot_read_is_ignored(): void
    {
        Storage::disk('imports')->put('imports/1/products.csv', "sku,name,price,stock\nA-1,One,1,0\nA-2,Two,1,0\n");
        Storage::disk('imports')->put(ProductsImport::progressPath('imports/1/products.csv'), 'not a progress record');

        (new ProcessProductImportJob($this->org->id, $this->admin->id, 'imports', 'imports/1/products.csv', Format::CSV))->handle();

        $this->assertSame(2, $this->finished[0]['stats']['imported']);
        $this->assertSame([], Storage::disk('imports')->allFiles());
    }
}
