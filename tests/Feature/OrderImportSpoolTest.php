<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domains\Catalog\Models\Product;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\User;
use App\Domains\Platform\Models\SystemSetting;
use App\Domains\Sales\Imports\OrdersImport;
use App\Domains\Sales\Models\Order;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Maatwebsite\Excel\Excel as Format;
use RuntimeException;
use Tests\TestCase;

/**
 * An order import keeps the file's rows in a temporary file until it has
 * seen every order. It should not need many times the room of the upload,
 * and when the disk is full it should say so before creating any order.
 */
final class OrderImportSpoolTest extends TestCase
{
    use RefreshDatabase;

    private string $directory;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        SystemSetting::set('installed', true, 'boolean');
        $this->directory = storage_path('framework/testing/spool-'.bin2hex(random_bytes(6)));
        File::ensureDirectoryExists($this->directory);

        $org = Organization::create(['name' => 'Org', 'email' => 'o@org.com', 'currency' => 'USD', 'timezone' => 'UTC']);
        $this->admin = User::create([
            'name' => 'Admin', 'email' => 'admin@org.com', 'password' => bcrypt('x'),
            'organization_id' => $org->id, 'role' => 'admin',
        ]);
        Product::create(['organization_id' => $org->id, 'sku' => 'WID-1', 'name' => 'Widget', 'price' => 10, 'currency' => 'USD', 'stock' => 100000, 'min_stock' => 0]);

        if (! in_array('spooltest', stream_get_wrappers(), true)) {
            stream_wrapper_register('spooltest', CountingDisk::class);
        }
        CountingDisk::$room = PHP_INT_MAX;
        CountingDisk::$written = 0;
        CountingDisk::$files = [];
        config(['excel.temporary_files.local_path' => 'spooltest://imports']);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->directory);

        parent::tearDown();
    }

    public function test_the_spool_takes_about_as_much_room_as_the_file(): void
    {
        $path = $this->lineItems(300);

        (new OrdersImport($this->admin, historical: true))->importFile($path, null, Format::CSV);

        $this->assertSame(100, Order::withoutGlobalScopes()->count());
        // The rows and the validated orders together, for a file of mostly
        // empty cells: the worst case, as an empty cell costs a byte in the
        // file. It was 14 times the file when every row kept its column
        // names; it is now about 5.5.
        $this->assertLessThan(6 * filesize($path), CountingDisk::$written);
    }

    public function test_a_full_disk_stops_the_import_with_a_clear_error_before_any_order(): void
    {
        $path = $this->lineItems(300);
        CountingDisk::$room = 2000;

        try {
            (new OrdersImport($this->admin, historical: true))->importFile($path, null, Format::CSV);
            $this->fail('The import should have stopped.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('not enough room', $e->getMessage());
        }

        $this->assertSame(0, Order::withoutGlobalScopes()->count());
    }

    /**
     * A sparse line-item file: three lines per order, most columns empty.
     */
    private function lineItems(int $lines): string
    {
        $rows = ['external_reference,order_date,customer_name,customer_email,currency,shipping,tax,discount,notes,product_sku,variant_sku,quantity,unit_price'];
        for ($n = 0; $n < $lines; $n++) {
            $rows[] = 'SHOP-'.intdiv($n, 3).',2026-01-05,,,,,,,,WID-1,,1,';
        }
        $path = $this->directory.'/orders.csv';
        file_put_contents($path, implode("\n", $rows)."\n");

        return $path;
    }
}

/**
 * A folder of in-memory files with a fixed amount of room, counting what is
 * written to it.
 */
final class CountingDisk
{
    public static int $room = PHP_INT_MAX;

    public static int $written = 0;

    /** @var array<string, string> */
    public static array $files = [];

    /** @var resource|null */
    public $context;

    private string $data = '';

    private int $position = 0;

    public function stream_open(string $path, string $mode): bool
    {
        self::$files[$path] = '';

        return true;
    }

    public function stream_write(string $bytes): int
    {
        $fits = max(0, min(strlen($bytes), self::$room - self::$written));
        $this->data = substr($this->data, 0, $this->position).substr($bytes, 0, $fits).substr($this->data, $this->position + $fits);
        $this->position += $fits;
        self::$written += $fits;

        return $fits;
    }

    public function stream_read(int $count): string
    {
        $bytes = substr($this->data, $this->position, $count);
        $this->position += strlen($bytes);

        return $bytes;
    }

    public function stream_seek(int $offset, int $whence = SEEK_SET): bool
    {
        $this->position = match ($whence) {
            SEEK_CUR => $this->position + $offset,
            SEEK_END => strlen($this->data) + $offset,
            default => $offset,
        };

        return true;
    }

    public function stream_tell(): int
    {
        return $this->position;
    }

    public function stream_eof(): bool
    {
        return $this->position >= strlen($this->data);
    }

    /** @return array<string, int> */
    public function stream_stat(): array
    {
        return ['size' => strlen($this->data)];
    }

    /** @return array<string, int>|false */
    public function url_stat(string $path, int $flags): array|false
    {
        return rtrim($path, '/') === 'spooltest://imports' ? ['mode' => 0040777] : (isset(self::$files[$path]) ? ['mode' => 0100666] : false);
    }

    public function unlink(string $path): bool
    {
        unset(self::$files[$path]);

        return true;
    }

    public function mkdir(string $path, int $mode, int $options): bool
    {
        return true;
    }
}
