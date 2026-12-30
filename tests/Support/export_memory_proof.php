<?php

/**
 * Runs GenerateDataExportJob over seeded order lines in a process of its own,
 * so the caller can cap its memory (see LargeExportMemoryTest). Uses its own
 * SQLite database and storage disk under the given directory.
 *
 * Prints one JSON line: the export's status, the rows in the file (headings
 * included), the sheet name, and the peak memory of the export alone.
 *
 * Usage: php -d memory_limit=192M export_memory_proof.php <directory> <lines>
 */

declare(strict_types=1);

use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\User;
use App\Domains\Reporting\Models\DataExport;
use App\Domains\Sales\Models\Order;
use App\Jobs\GenerateDataExportJob;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use OpenSpout\Reader\XLSX\Reader;

[$directory, $lines] = [$argv[1], (int) $argv[2]];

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

$linesPerOrder = 5;
$now = now()->toDateTimeString();
$orders = [];
$items = [];

for ($order = 1; $order <= intdiv($lines, $linesPerOrder); $order++) {
    $orders[] = [
        'id' => $order, 'organization_id' => $organization->id, 'order_number' => 'ORD-'.$order,
        'customer_name' => 'Customer '.$order, 'customer_email' => "customer{$order}@example.test",
        'status' => 'pending', 'subtotal' => 50, 'tax' => 0, 'shipping' => 0, 'total' => 50,
        'currency' => 'USD', 'order_date' => $now, 'created_at' => $now, 'updated_at' => $now,
    ];

    for ($line = 1; $line <= $linesPerOrder; $line++) {
        $items[] = [
            'order_id' => $order, 'product_name' => "Product {$line}", 'sku' => "SKU-{$order}-{$line}",
            'quantity' => 1, 'unit_price' => 10, 'subtotal' => 10, 'tax' => 0, 'total' => 10,
            'created_at' => $now, 'updated_at' => $now,
        ];
    }

    if (count($orders) === 500 || $order === intdiv($lines, $linesPerOrder)) {
        DB::table('orders')->insert($orders);
        DB::table('order_items')->insert($items);
        $orders = $items = [];
    }
}

$export = DataExport::create([
    'organization_id' => $organization->id, 'user_id' => $user->id, 'type' => 'order_lines',
    'filename' => 'order_lines.xlsx', 'disk' => 'local', 'path' => 'exports/order_lines.xlsx',
    'filters' => [], 'status' => 'pending', 'row_count' => Order::query()->withoutGlobalScopes()->count() * $linesPerOrder,
]);

$started = microtime(true);
memory_reset_peak_usage();
(new GenerateDataExportJob($export->id))->handle();
$exportPeak = memory_get_peak_usage(true);
$seconds = microtime(true) - $started;

if (! Storage::disk('local')->exists($export->path)) {
    fwrite(STDERR, 'The export file is missing.');
    exit(1);
}

// Count the rows by streaming the file back, so the count itself stays small.
$reader = new Reader;
$reader->open(Storage::disk('local')->path($export->path));
$rows = 0;
$sheets = [];
foreach ($reader->getSheetIterator() as $sheet) {
    $sheets[] = $sheet->getName();
    foreach ($sheet->getRowIterator() as $row) {
        $rows++;
    }
}
$reader->close();

echo json_encode([
    'status' => DataExport::withoutGlobalScopes()->findOrFail($export->id)->status,
    'lines' => $lines,
    'rows' => $rows,
    'sheets' => $sheets,
    'bytes' => Storage::disk('local')->size($export->path),
    'seconds' => round($seconds, 1),
    'export_peak_mb' => round($exportPeak / 1048576, 1),
    'process_peak_mb' => round(memory_get_peak_usage(true) / 1048576, 1),
]), PHP_EOL;
