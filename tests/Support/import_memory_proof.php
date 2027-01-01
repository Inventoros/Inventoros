<?php

/**
 * Runs a queued order or product import over a generated file in a process
 * of its own, so the caller can cap its memory (see LargeImportMemoryTest).
 * Uses its own SQLite database and storage disk under the given directory.
 *
 * Orders: one row per line, ten lines per order, over 200 products,
 * recorded as historical orders. Products: one new product per row.
 *
 * Prints one JSON line: what the import reported, the rows it made, and the
 * peak memory of the import alone.
 *
 * Usage: php -d memory_limit=192M import_memory_proof.php <directory> <orders|products> <Csv|Xlsx> <rows>
 */

declare(strict_types=1);

use App\Domains\Catalog\Models\Product;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\User;
use App\Domains\Sales\Models\Order;
use App\Jobs\ProcessOrderImportJob;
use App\Jobs\ProcessProductImportJob;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;

[$directory, $kind, $format, $rows] = [$argv[1], $argv[2], $argv[3], (int) $argv[4]];

require __DIR__.'/../../vendor/autoload.php';

// Set before the application boots, so the caller's environment (a test run)
// does not leak in. The cell cache stays at its default.
$database = $directory.'/database.sqlite';
touch($database);

foreach ([
    'EXCEL_CACHE_DRIVER' => 'memory', 'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => $database, 'DB_URL' => '',
    'CACHE_STORE' => 'array', 'MAIL_MAILER' => 'array', 'QUEUE_CONNECTION' => 'sync',
] as $name => $value) {
    putenv("{$name}={$value}");
    $_ENV[$name] = $_SERVER[$name] = $value;
}

foreach (['app', 'framework/cache', 'framework/views', 'logs'] as $folder) {
    is_dir("{$directory}/{$folder}") || mkdir("{$directory}/{$folder}", 0777, true);
}

$app = require __DIR__.'/../../bootstrap/app.php';
$app->useStoragePath($directory);
$app->make(Kernel::class)->bootstrap();

// A throwaway database: skip the disk syncs that slow migrating it.
DB::statement('PRAGMA synchronous = OFF');
Artisan::call('migrate', ['--force' => true]);

$organization = Organization::create([
    'name' => 'Memory Org', 'email' => 'memory@org.test', 'currency' => 'USD', 'timezone' => 'UTC',
]);
$user = User::create([
    'name' => 'Memory', 'email' => 'memory@user.test', 'password' => 'password',
    'organization_id' => $organization->id, 'role' => 'admin',
]);

$now = now()->toDateTimeString();
if ($kind === 'orders') {
    $products = [];
    for ($i = 1; $i <= 200; $i++) {
        $products[] = [
            'organization_id' => $organization->id, 'sku' => "SKU-{$i}", 'name' => "Product {$i}",
            'price' => 10, 'currency' => 'USD', 'stock' => 0, 'min_stock' => 0, 'is_active' => true,
            'created_at' => $now, 'updated_at' => $now,
        ];
    }
    DB::table('products')->insert($products);

    $headings = ['external_reference', 'order_date', 'status', 'customer_name', 'customer_email', 'product_sku', 'quantity', 'unit_price', 'notes'];
    $line = fn (int $n): array => [
        'SHOP-'.intdiv($n, 10), '2026-01-05', 'delivered', 'Customer '.intdiv($n, 10), 'c'.intdiv($n, 100).'@example.test',
        'SKU-'.(($n % 200) + 1), 2, 9.5, $n % 10 === 0 ? 'Imported from the old shop' : '',
    ];
} else {
    $headings = ['sku', 'name', 'price', 'stock', 'purchase_price', 'min_stock', 'category', 'status', 'notes'];
    $line = fn (int $n): array => [
        "ITEM-{$n}", "Item number {$n}", 12.5, 0, 6.25, 1, 'Category '.($n % 20), 'active', 'Bulk loaded',
    ];
}

// Write the file a row at a time.
$path = "imports/{$organization->id}/memory.".strtolower($format);
Storage::disk('local')->makeDirectory(dirname($path));
$file = Storage::disk('local')->path($path);
if ($format === 'Xlsx') {
    $writer = new Writer;
    $writer->openToFile($file);
    $writer->addRow(Row::fromValues($headings));
    for ($n = 0; $n < $rows; $n++) {
        $writer->addRow(Row::fromValues($line($n)));
    }
    $writer->close();
} else {
    $handle = fopen($file, 'wb');
    fputcsv($handle, $headings, escape: '');
    for ($n = 0; $n < $rows; $n++) {
        fputcsv($handle, $line($n), escape: '');
    }
    fclose($handle);
}
$bytes = filesize($file);

$stats = null;
add_action('import_finished', function (string $type, int $organizationId, $importer, array $result) use (&$stats): void {
    $stats = $result;
});

$started = microtime(true);
gc_collect_cycles();
memory_reset_peak_usage();
$job = $kind === 'orders'
    ? new ProcessOrderImportJob($organization->id, $user->id, 'local', $path, true, false, $format)
    : new ProcessProductImportJob($organization->id, $user->id, 'local', $path, $format);
$job->handle();
$importPeak = memory_get_peak_usage(true);
$seconds = microtime(true) - $started;

echo json_encode([
    'status' => $stats['status'] ?? null,
    'kind' => $kind,
    'format' => $format,
    'rows' => $rows,
    'imported' => $stats['stats']['imported'] ?? null,
    'errors' => count($stats['stats']['errors'] ?? []),
    'made' => $kind === 'orders'
        ? DB::table('order_items')->count()
        : Product::withoutGlobalScopes()->count(),
    'orders' => $kind === 'orders' ? Order::withoutGlobalScopes()->count() : null,
    'bytes' => $bytes,
    'seconds' => round($seconds, 1),
    'import_peak_mb' => round($importPeak / 1048576, 1),
    'process_peak_mb' => round(memory_get_peak_usage(true) / 1048576, 1),
]), PHP_EOL;
