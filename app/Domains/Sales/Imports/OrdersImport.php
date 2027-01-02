<?php

declare(strict_types=1);

namespace App\Domains\Sales\Imports;

use App\Domains\Catalog\Models\Product;
use App\Domains\Catalog\Models\ProductVariant;
use App\Domains\Organizations\Models\User;
use App\Domains\Platform\Support\SequenceNumberRetry;
use App\Domains\Sales\Enums\OrderStatus;
use App\Domains\Sales\Models\Customer;
use App\Domains\Sales\Models\Order;
use App\Domains\Sales\Services\OrderService;
use App\Domains\Stock\Models\Warehouse;
use App\Models\Scopes\OrganizationScope;
use App\Support\SpreadsheetRowReader;
use App\Support\SpreadsheetSafety;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Maatwebsite\Excel\Concerns\ToCollection;
use Maatwebsite\Excel\Concerns\WithHeadingRow;
use Maatwebsite\Excel\Exceptions\NoTypeDetectedException;
use Maatwebsite\Excel\Facades\Excel;
use PhpOffice\PhpSpreadsheet\Exception as SpreadsheetException;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use RuntimeException;
use Throwable;

/**
 * Imports sales orders (e.g. when migrating from another system).
 *
 * File format: one row per order LINE. Rows sharing an external_reference
 * form one order; they need not be adjacent. Order-level columns (order_date,
 * status, customer_name, customer_email, order_tax, order_shipping, currency,
 * shipped_at, delivered_at, notes) are read from the first non-blank value
 * among the order's rows, so they may be repeated on every line or given only
 * once. Line columns: product_sku and/or variant_sku, quantity, unit_price
 * (blank = the product's price in the order currency), line_tax, unit_cost
 * (see below). The
 * line-items order export uses the same column names, so its file can be
 * imported elsewhere once external_reference is filled in.
 *
 * Import a file with importFile(), not Excel::import(): see importFile().
 * It streams a CSV or XLSX, so memory does not grow with the file: rows wait
 * in a temporary file, not in memory, until every order has been seen.
 *
 * Processing:
 *  1. Every row is validated and every SKU resolved BEFORE any order is
 *     created. Problems are reported per row.
 *  2. Each order is all-or-nothing: if any of its rows is invalid, or
 *     creation fails (e.g. insufficient stock), none of its lines are kept
 *     and nothing it touched (customer, stock) is committed.
 *  3. An external_reference already present on one of this organization's
 *     orders is skipped with a warning, so re-importing a file never
 *     duplicates orders.
 *  4. Orders are created through OrderService, so stock is decremented, bins
 *     consumed, serials allocated and variant stock used exactly like an
 *     order entered by hand; insufficient stock fails that order.
 *
 * Historical mode records the orders and their lines WITHOUT touching
 * inventory (no availability check, no decrement, no ledger rows, no serial
 * allocation). Use it for past orders whose goods left long ago, where
 * current stock already reflects them. Cancelled orders never move stock in
 * either mode.
 *
 * Integrations (the `order_created` action: order.created webhooks and plugin
 * listeners):
 *  - Historical imports NEVER announce their orders. They are records of
 *    sales that already happened, often long ago; firing order.created would
 *    make a downstream system (fulfilment, accounting, a shop) act on them as
 *    new sales.
 *  - Stock-adjusting imports announce each order by default, because they
 *    behave like orders entered by hand (stock moves, so integrations that
 *    track orders or stock should hear about them). $notifyIntegrations =
 *    false turns this off, e.g. when migrating live-but-already-synced
 *    orders.
 *
 * Unit cost (order_items.unit_cost, which margin and turnover reports use):
 *  - An optional unit_cost column is recorded as-is and is not an estimate.
 *  - Without it, the line gets the cost OrderService captures (the variant's
 *    or product's current purchase price). On a HISTORICAL import that cost
 *    is marked as an estimate (unit_cost_backfilled_at), because the goods
 *    were sold at some earlier, unknown cost. On a stock-adjusting import it
 *    is not: the order behaves like one entered by hand today.
 *
 * Customers are matched to an existing customer of this organization by
 * email (case-insensitive); otherwise a customer record is created (named by
 * customer_name, or the email when no name is given). Orders with neither a
 * name nor an email are recorded without a customer record.
 */
final class OrdersImport implements ToCollection, WithHeadingRow
{
    private const SKU_CACHE_SIZE = 1000;

    private const ORDER_FIELDS = [
        'order_date', 'status', 'customer_name', 'customer_email', 'order_tax',
        'order_shipping', 'currency', 'shipped_at', 'delivered_at', 'notes',
    ];

    private int $organizationId;

    private int $imported = 0;

    private int $skipped = 0;

    private int $failed = 0;

    /** @var array<int, array{row: int, errors: array<int, string>}> By row number. */
    private array $errors = [];

    /** @var array<int, array{row: int, warnings: array<int, string>}> By row number. */
    private array $warnings = [];

    /**
     * Products and variants looked up by SKU, up to SKU_CACHE_SIZE of each
     * (then the cache starts over, so a file with many SKUs stays small).
     *
     * @var array<string, Product|null>
     */
    private array $productsBySku = [];

    /** @var array<string, ProductVariant|null> */
    private array $variantsBySku = [];

    /** @var array<string, int> Customers created or matched in this run, by lowercased email or name. */
    private array $customerIds = [];

    /** @var resource|null The file's rows, spooled while the file is read. */
    private $spool = null;

    private int $spoolLength = 0;

    /** @var resource|null The validated orders waiting to be created. */
    private $validSpool = null;

    /** @var array<int|string, string> Each order's rows: their spool offsets, packed, by reference. */
    private array $lineOffsets = [];

    /** @var array<int, array<int, int|string>> The lists of names of the spooled values, each kept once. */
    private array $columnLists = [];

    /** @var array<string, int> Each list of names (serialized) and its place in the lists above. */
    private array $columnListIds = [];

    public function __construct(
        private readonly User $importer,
        private readonly bool $historical = false,
        private readonly bool $notifyIntegrations = true,
    ) {
        $this->organizationId = (int) $importer->organization_id;
    }

    /**
     * Import rows Laravel Excel has read (Excel::import()). importFile()
     * streams the file instead; both end up in the same place.
     *
     * @param  Collection<int, Collection<string, mixed>>  $rows
     */
    public function collection(Collection $rows): void
    {
        $this->begin();

        foreach ($rows as $index => $row) {
            $this->addRow($index + 2, $row->toArray()); // header row + 0-based index
        }

        $this->finish();
    }

    /**
     * Read a file and import it. Use this, not Excel::import().
     *
     * Excel::import() runs the whole file inside one database transaction
     * (Laravel Excel's default transaction handler), which would wrap every
     * order's transaction. Each order must commit on its own, and its number
     * retry must be able to restart the order's outermost transaction (see
     * createOrder), so the rows are read without that wrapper.
     *
     * A CSV or XLSX is streamed a row at a time (SpreadsheetRowReader), so a
     * large file is never held in memory: the rows wait in a temporary file
     * until every order has been seen. Other formats (XLS) are read whole.
     */
    public function importFile(string|UploadedFile $file, ?string $disk = null, ?string $readerType = null): self
    {
        $streamed = SpreadsheetRowReader::withLocalFile($file, $disk, function (string $path) use ($readerType): bool {
            try {
                $type = $readerType ?? SpreadsheetRowReader::identify($path);
            } catch (SpreadsheetException $e) {
                throw new NoTypeDetectedException('', 0, $e);
            }

            if (! SpreadsheetRowReader::streams($type)) {
                return false;
            }

            $this->begin();
            foreach ((new SpreadsheetRowReader)->rows($path, $type) as [, $rowNumber, $cells]) {
                $this->addRow($rowNumber, $cells);
            }
            $this->finish();

            return true;
        });

        if (! $streamed) {
            $this->collection(Excel::toCollection($this, $file, $disk, $readerType)->first() ?? collect());
        }

        return $this;
    }

    /**
     * Start a run: an empty spool for the rows and an empty index of where
     * each order's rows are in it.
     */
    private function begin(): void
    {
        $this->closeSpools();
        $this->spool = self::openSpool();
        $this->spoolLength = 0;
        $this->lineOffsets = [];
        $this->columnLists = $this->columnListIds = [];
    }

    /**
     * Take one row: blank rows are skipped, a row without a reference is an
     * error, and any other row is spooled under its order's reference. Rows
     * of one order need not be adjacent.
     *
     * @param  array<int|string, mixed>  $row
     */
    private function addRow(int $rowNumber, array $row): void
    {
        $data = $this->normalise($row);

        if ($this->isBlank($data)) {
            return;
        }

        $reference = $data['external_reference'] ?? null;
        if ($reference === null) {
            $this->error($rowNumber, 'The external reference field is required.');

            return;
        }

        $offset = $this->write($this->spool, $this->spoolLength, $this->packLine($rowNumber, $data));
        $this->lineOffsets[$reference] = ($this->lineOffsets[$reference] ?? '').pack('J', $offset);
    }

    /**
     * Validate every order, then create the valid ones, each in its own
     * transaction. Orders are taken in the order their first row appears.
     */
    private function finish(): void
    {
        try {
            $existing = $this->existingReferences(array_map('strval', array_keys($this->lineOffsets)));

            // Phase 1: validate every order before creating any. The valid
            // ones wait in a second spool.
            $this->validSpool = self::openSpool();
            $validLength = 0;

            foreach ($this->lineOffsets as $reference => $offsets) {
                $reference = (string) $reference;
                $lines = array_map(fn (int $offset): array => $this->unpackLine($this->read($this->spool, $offset)), array_values(unpack('J*', $offsets)));

                if (isset($existing[$reference])) {
                    $this->skipped++;
                    $this->warn($lines[0]['row'], "Order '{$reference}' already exists; skipped.");

                    continue;
                }

                $order = $this->validateOrder($reference, $lines);
                if ($order === null) {
                    $this->failed++;

                    continue;
                }

                $this->write($this->validSpool, $validLength, $this->packOrder($order));
            }

            $this->lineOffsets = [];
            unset($existing, $lines, $order);

            // Phase 2: create each valid order in its own transaction.
            $offset = 0;
            while ($offset < $validLength) {
                $order = $this->unpackOrder($this->read($this->validSpool, $offset));
                $offset = (int) ftell($this->validSpool);
                $this->createOrder($order);
            }
        } finally {
            $this->closeSpools();
        }
    }

    /**
     * A file in the import folder, removed from the folder as soon as it is
     * open: it lasts as long as the handle, so it goes when the worker does,
     * even if the worker is killed.
     *
     * @return resource
     */
    private static function openSpool()
    {
        $path = SpreadsheetRowReader::temporaryDirectory().DIRECTORY_SEPARATOR.'import-'.bin2hex(random_bytes(16)).'.spool';
        $spool = @fopen($path, 'x+b') ?: throw new RuntimeException("Cannot open a temporary file for the import in {$path}.");
        @unlink($path);

        return $spool;
    }

    /**
     * A row as it is spooled: its number and its cells, packed.
     *
     * @param  array<int|string, mixed>  $data
     * @return array{0: int, 1: array{0: int, 1: array<int, mixed>}}
     */
    private function packLine(int $rowNumber, array $data): array
    {
        return [$rowNumber, $this->pack($data)];
    }

    /**
     * @param  array{0: int, 1: array{0: int, 1: array<int, mixed>}}  $packed
     * @return array{row: int, data: array<int|string, mixed>}
     */
    private function unpackLine(array $packed): array
    {
        return ['row' => $packed[0], 'data' => $this->unpack($packed[1])];
    }

    /**
     * A validated order as it is spooled, its header and lines packed.
     *
     * @param  array{reference: string, row: int, header: array<string, mixed>, items: array<int, array<string, mixed>>, costs: array<int, float|null>}  $order
     * @return array<int, mixed>
     */
    private function packOrder(array $order): array
    {
        return [$order['reference'], $order['row'], $this->pack($order['header']), array_map($this->pack(...), $order['items']), $order['costs']];
    }

    /**
     * @param  array<int, mixed>  $packed
     * @return array{reference: string, row: int, header: array<string, mixed>, items: array<int, array<string, mixed>>, costs: array<int, float|null>}
     */
    private function unpackOrder(array $packed): array
    {
        return [
            'reference' => $packed[0], 'row' => $packed[1], 'header' => $this->unpack($packed[2]),
            'items' => array_map($this->unpack(...), $packed[3]), 'costs' => $packed[4],
        ];
    }

    /**
     * Values keyed by name, as which list of names they have (each list is
     * kept once) and the values that are not null, by place. Most cells of
     * a line-item file are empty, and the names are the same on every row.
     *
     * @param  array<int|string, mixed>  $values
     * @return array{0: int, 1: array<int, mixed>}
     */
    private function pack(array $values): array
    {
        $names = array_keys($values);
        $signature = serialize($names);
        if (! isset($this->columnListIds[$signature])) {
            $this->columnListIds[$signature] = count($this->columnLists);
            $this->columnLists[] = $names;
        }

        return [$this->columnListIds[$signature], array_filter(array_values($values), fn (mixed $value): bool => $value !== null)];
    }

    /**
     * @param  array{0: int, 1: array<int, mixed>}  $packed
     * @return array<int|string, mixed>
     */
    private function unpack(array $packed): array
    {
        $names = $this->columnLists[$packed[0]];

        return $names === [] ? [] : array_combine($names, array_replace(array_fill(0, count($names), null), $packed[1]));
    }

    /**
     * Append a record to a spool and return where it starts.
     *
     * @param  resource  $spool
     * @param  array<int|string, mixed>  $record
     */
    private function write($spool, int &$length, array $record): int
    {
        $bytes = serialize($record);
        $bytes = pack('N', strlen($bytes)).$bytes;
        $offset = $length;

        fseek($spool, $offset);
        $written = 0;
        while ($written < strlen($bytes)) {
            $count = fwrite($spool, substr($bytes, $written));
            if ($count === false || $count === 0) {
                // Nothing has been created yet: rows are spooled, and orders
                // validated, before the first order is made.
                throw new RuntimeException('There is not enough room for the import\'s temporary file in '.SpreadsheetRowReader::temporaryDirectory().'. Free some disk space, or import the file in smaller parts.');
            }
            $written += $count;
        }
        $length += strlen($bytes);

        return $offset;
    }

    /**
     * Read the record that starts at $offset, leaving the spool just after it.
     *
     * @param  resource  $spool
     * @return array<string, mixed>
     */
    private function read($spool, int $offset): array
    {
        fseek($spool, $offset);
        $size = unpack('N', (string) fread($spool, 4))[1];

        return unserialize((string) fread($spool, $size), ['allowed_classes' => false]);
    }

    private function closeSpools(): void
    {
        foreach ([$this->spool, $this->validSpool] as $spool) {
            if (is_resource($spool)) {
                fclose($spool);
            }
        }
        $this->spool = $this->validSpool = null;
    }

    /**
     * @return array{imported: int, skipped: int, failed: int, errors: array<int, mixed>, warnings: array<int, mixed>}
     */
    public function getStats(): array
    {
        ksort($this->errors);
        ksort($this->warnings);

        return [
            'imported' => $this->imported,
            'skipped' => $this->skipped,
            'failed' => $this->failed,
            'errors' => array_values($this->errors),
            'warnings' => array_values($this->warnings),
        ];
    }

    /**
     * Validate one order's rows and resolve its SKUs.
     *
     * @param  array<int, array{row: int, data: array<string, mixed>}>  $lines
     * @return array<string, mixed>|null The order payload, or null when invalid.
     */
    private function validateOrder(string $reference, array $lines): ?array
    {
        $header = [];
        foreach (self::ORDER_FIELDS as $field) {
            foreach ($lines as $line) {
                if (($line['data'][$field] ?? null) !== null) {
                    $header[$field] = $line['data'][$field];

                    break;
                }
            }
        }

        $ok = true;
        $items = [];
        $costs = [];

        foreach ($lines as $index => $line) {
            // Order-level rules are checked on the first row with the resolved
            // header, so a missing order_date is reported once.
            $data = $index === 0 ? array_merge($line['data'], $header) : $line['data'];
            $messages = $this->validateRow($data, $index === 0);

            if ($messages === []) {
                [$item, $message] = $this->resolveLine($data);
                if ($message !== null) {
                    $messages[] = $message;
                } else {
                    $items[] = $item;
                    $costs[] = ($data['unit_cost'] ?? null) === null ? null : round((float) $data['unit_cost'], 2);
                }
            }

            if ($messages !== []) {
                $ok = false;
                foreach ($messages as $message) {
                    $this->error($line['row'], $message);
                }
            }
        }

        if (! $ok) {
            return null;
        }

        return [
            'reference' => $reference,
            'row' => $lines[0]['row'],
            'header' => $header,
            'items' => $items,
            'costs' => $costs,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<int, string>
     */
    private function validateRow(array $data, bool $withOrderRules): array
    {
        $rules = [
            'product_sku' => 'nullable|string|max:255|required_without:variant_sku',
            'variant_sku' => 'nullable|string|max:255',
            'quantity' => 'required|integer|min:1|max:2147483647',
            'unit_price' => 'nullable|numeric|decimal:0,2|min:0|max:99999999.99',
            'line_tax' => 'nullable|numeric|decimal:0,2|min:0|max:99999999.99',
            'unit_cost' => 'nullable|numeric|decimal:0,2|min:0|max:99999999.99',
        ];

        if ($withOrderRules) {
            $rules += [
                'external_reference' => 'required|string|max:255',
                'order_date' => 'required|date',
                'status' => ['nullable', Rule::in(OrderStatus::values())],
                'customer_name' => 'nullable|string|max:255',
                'customer_email' => 'nullable|email|max:255',
                'order_tax' => 'nullable|numeric|decimal:0,2|min:0|max:99999999.99',
                'order_shipping' => 'nullable|numeric|decimal:0,2|min:0|max:99999999.99',
                'currency' => ['nullable', 'string', Rule::in(array_keys(config('currencies.supported', [])))],
                'shipped_at' => 'nullable|date',
                'delivered_at' => 'nullable|date',
                'notes' => 'nullable|string|max:65535',
            ];
        }

        $messages = Validator::make($data, $rules, [
            'product_sku.required_without' => 'Each line needs a product_sku or a variant_sku.',
        ])->errors()->all();

        // A pending or processing order has not shipped: a shipped_at on it
        // would mark goods as gone that the order still holds.
        if ($withOrderRules && ($data['shipped_at'] ?? null) !== null
            && in_array($data['status'] ?? OrderStatus::PENDING->value, [OrderStatus::PENDING->value, OrderStatus::PROCESSING->value], true)) {
            $messages[] = 'shipped_at can only be set on a shipped, delivered or cancelled order.';
        }

        return $messages;
    }

    /**
     * Resolve a line's SKUs to this organization's product (and variant).
     *
     * @param  array<string, mixed>  $data
     * @return array{0: array<string, mixed>|null, 1: string|null}
     */
    private function resolveLine(array $data): array
    {
        $productSku = $data['product_sku'] ?? null;
        $variantSku = $data['variant_sku'] ?? null;
        $variant = null;

        if ($variantSku !== null) {
            $variant = $this->variant($variantSku);
            if ($variant === null) {
                return [null, "Unknown variant SKU '{$variantSku}'."];
            }
            $product = $variant->product()->withoutGlobalScope(OrganizationScope::class)->first();
            if ($product === null || $product->organization_id !== $this->organizationId) {
                return [null, "Unknown variant SKU '{$variantSku}'."];
            }
            if ($productSku !== null && $product->sku !== $productSku) {
                return [null, "Variant SKU '{$variantSku}' does not belong to product SKU '{$productSku}'."];
            }
        } else {
            $product = $this->product((string) $productSku);

            if ($product === null) {
                // A variant SKU in the product_sku column is accepted too.
                $variant = $this->variant((string) $productSku);
                $product = $variant?->product()->withoutGlobalScope(OrganizationScope::class)->first();

                if ($product === null || $product->organization_id !== $this->organizationId) {
                    return [null, "Unknown SKU '{$productSku}'."];
                }
            } elseif ($product->stocksOnVariants()) {
                return [null, "Product '{$productSku}' is sold by variant; add a variant_sku."];
            }
        }

        $item = [
            'product_id' => $product->id,
            'product_variant_id' => $variant?->id,
            'quantity' => (int) $data['quantity'],
        ];
        if (($data['unit_price'] ?? null) !== null) {
            $item['unit_price'] = round((float) $data['unit_price'], 2);
        }
        if (($data['line_tax'] ?? null) !== null) {
            $item['tax'] = round((float) $data['line_tax'], 2);
        }

        return [$item, null];
    }

    /**
     * Create one validated order (and its customer, if new) atomically.
     *
     * @param  array<string, mixed>  $order
     */
    private function createOrder(array $order): void
    {
        $header = $order['header'];
        $status = $header['status'] ?? OrderStatus::PENDING->value;
        $adjustStock = ! $this->historical && $status !== OrderStatus::CANCELLED->value;

        $attempts = 0;

        try {
            // The retry loop owns the order's transaction (not the other way
            // round), and OrderService's own SequenceNumberRetry defers to
            // it: an order-number collision rolls back the WHOLE order and
            // re-runs it in a fresh transaction. Retrying inside a transaction
            // that is still open would, under MySQL's REPEATABLE READ, re-read
            // the same snapshot and collide on every attempt. The closure may
            // run more than once, so counters and warnings are applied only
            // after it returns.
            $outcome = SequenceNumberRetry::create(fn () => DB::transaction(function () use ($order, $header, $status, $adjustStock, &$attempts) {
                if ($attempts++ > 0) {
                    // The per-run customer cache may point at a customer the
                    // rolled-back attempt created.
                    $this->customerIds = [];
                }

                // Re-check under the transaction: another import may have
                // created this reference since phase 1.
                if ($this->existingReferences([$order['reference']]) !== []) {
                    return 'skipped';
                }

                [$customerId, $customerName, $customerEmail] = $this->resolveCustomer(
                    $header['customer_name'] ?? null,
                    $header['customer_email'] ?? null,
                );

                $created = app(OrderService::class)->create([
                    'external_reference' => $order['reference'],
                    'customer_id' => $customerId,
                    'customer_name' => $customerName,
                    'customer_email' => $customerEmail,
                    'status' => $status,
                    // A historical order (stock untouched) records a sale that
                    // already happened: there is nothing left to approve.
                    'approval_status' => $adjustStock ? null : 'not_required',
                    'order_date' => $header['order_date'],
                    'shipped_at' => $header['shipped_at'] ?? null,
                    'delivered_at' => $header['delivered_at'] ?? null,
                    'tax' => $header['order_tax'] ?? 0,
                    'shipping' => $header['order_shipping'] ?? 0,
                    'currency' => $header['currency'] ?? $this->organizationCurrency(),
                    'notes' => $header['notes'] ?? null,
                    'warehouse_id' => $this->defaultWarehouseId(),
                    'items' => $order['items'],
                ], $this->importer, 'import', $adjustStock, $this->announcesOrders());

                $this->applyUnitCosts($created, $order['costs']);

                return 'imported';
            }));

            if ($outcome === 'skipped') {
                $this->skipped++;
                $this->warn($order['row'], "Order '{$order['reference']}' already exists; skipped.");
            } else {
                $this->imported++;
            }
        } catch (Throwable $e) {
            $this->failed++;
            // The per-run customer cache may point at a customer that the
            // rollback just removed.
            $this->customerIds = [];

            $message = $e instanceof QueryException
                ? 'The order could not be saved due to a database error.'
                : $e->getMessage();

            if ($e instanceof QueryException) {
                Log::error('Order import row failed with database error', [
                    'organization_id' => $this->organizationId,
                    'external_reference' => $order['reference'],
                    'error' => $e->getMessage(),
                ]);
            }

            $this->error($order['row'], "Order '{$order['reference']}' was not imported: {$message}");
        }
    }

    /**
     * Record each line's unit cost: the file's value when given (as-is, not an
     * estimate), otherwise keep the cost OrderService captured and, on a
     * historical import, mark it as an estimate. Lines are matched to the
     * file's rows by creation order (OrderService inserts them in order).
     *
     * @param  array<int, float|null>  $costs
     */
    private function applyUnitCosts(Order $order, array $costs): void
    {
        $items = $order->items()->orderBy('id')->get(['id', 'unit_cost']);

        foreach ($items as $index => $item) {
            $cost = $costs[$index] ?? null;

            if ($cost !== null) {
                $item->newQuery()->whereKey($item->id)->update([
                    'unit_cost' => $cost,
                    'unit_cost_backfilled_at' => null,
                ]);
            } elseif ($this->historical && $item->unit_cost !== null) {
                $item->newQuery()->whereKey($item->id)->update(['unit_cost_backfilled_at' => now()]);
            }
        }
    }

    /**
     * Match the customer by email, else create one. Returns the customer id
     * and the name/email to snapshot on the order.
     *
     * @return array{0: int|null, 1: string, 2: string|null}
     */
    private function resolveCustomer(?string $name, ?string $email): array
    {
        if ($name === null && $email === null) {
            return [null, 'Imported customer', null];
        }

        $key = $email !== null ? 'e:'.mb_strtolower($email) : 'n:'.mb_strtolower($name);
        $customers = Customer::withoutGlobalScope(OrganizationScope::class)
            ->where('organization_id', $this->organizationId);

        $customer = null;
        if (isset($this->customerIds[$key])) {
            $customer = (clone $customers)->find($this->customerIds[$key]);
        }
        if ($customer === null && $email !== null) {
            $customer = (clone $customers)->whereRaw('LOWER(email) = ?', [mb_strtolower($email)])->first();
        }
        if ($customer === null && $email === null) {
            $customer = (clone $customers)->whereRaw('LOWER(name) = ?', [mb_strtolower((string) $name)])->whereNull('email')->first();
        }

        if ($customer === null) {
            $customer = Customer::create([
                'organization_id' => $this->organizationId,
                'name' => mb_substr((string) SpreadsheetSafety::sanitiseImport($name ?? $email), 0, 255),
                'email' => $email,
                'is_active' => true,
            ]);
        }

        $this->customerIds[$key] = $customer->id;

        return [$customer->id, $name ?? $customer->name, $email ?? $customer->email];
    }

    private function product(string $sku): ?Product
    {
        if (! array_key_exists($sku, $this->productsBySku)) {
            if (count($this->productsBySku) >= self::SKU_CACHE_SIZE) {
                $this->productsBySku = [];
            }
            $this->productsBySku[$sku] = Product::withoutGlobalScope(OrganizationScope::class)
                ->where('organization_id', $this->organizationId)
                ->where('sku', $sku)
                ->first();
        }

        return $this->productsBySku[$sku];
    }

    private function variant(string $sku): ?ProductVariant
    {
        if (! array_key_exists($sku, $this->variantsBySku)) {
            if (count($this->variantsBySku) >= self::SKU_CACHE_SIZE) {
                $this->variantsBySku = [];
            }
            $this->variantsBySku[$sku] = ProductVariant::query()
                ->where('organization_id', $this->organizationId)
                ->where('sku', $sku)
                ->first();
        }

        return $this->variantsBySku[$sku];
    }

    /**
     * Whether created orders fire `order_created` (webhooks + plugins).
     * Historical imports never do; see the class docblock.
     */
    private function announcesOrders(): bool
    {
        return ! $this->historical && $this->notifyIntegrations;
    }

    private function organizationCurrency(): string
    {
        return $this->importer->organization?->currency
            ?? config('currencies.default', 'USD');
    }

    private function defaultWarehouseId(): ?int
    {
        $id = Warehouse::withoutGlobalScope(OrganizationScope::class)
            ->where('organization_id', $this->organizationId)
            ->where('is_default', true)
            ->value('id');

        return $id === null ? null : (int) $id;
    }

    /**
     * The given references that already exist on this organization's orders,
     * including soft-deleted ones (they still hold the unique reference).
     *
     * @param  array<int, string>  $references
     * @return array<string, true>
     */
    private function existingReferences(array $references): array
    {
        $found = [];

        foreach (array_chunk($references, 500) as $chunk) {
            Order::withoutGlobalScopes()
                ->where('organization_id', $this->organizationId)
                ->whereIn('external_reference', $chunk)
                ->pluck('external_reference')
                ->each(function ($reference) use (&$found) {
                    $found[(string) $reference] = true;
                });
        }

        return $found;
    }

    /**
     * Drop the apostrophe the line-items export puts in front of a cell that
     * starts like a formula (so "'-100-BLK" reads as the SKU "-100-BLK"),
     * trim cells, turn blanks into null, stringify identifiers, convert
     * spreadsheet serial dates, and strip formula triggers from free text.
     *
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function normalise(array $row): array
    {
        $data = [];

        foreach ($row as $key => $value) {
            if (is_string($value)) {
                $value = trim(SpreadsheetSafety::restore($value));
            }
            if ($value === '' || $value === null) {
                $value = null;
            } elseif (is_float($value) || is_int($value)) {
                if (in_array($key, ['external_reference', 'product_sku', 'variant_sku'], true)) {
                    $value = (string) $value;
                }
            }

            $data[(string) $key] = $value;
        }

        foreach (['order_date', 'shipped_at', 'delivered_at'] as $key) {
            $data[$key] = $this->parseDate($data[$key] ?? null);
        }

        foreach (['customer_name', 'notes'] as $key) {
            if (isset($data[$key])) {
                $data[$key] = SpreadsheetSafety::sanitiseImport((string) $data[$key]);
            }
        }

        if (isset($data['status']) && is_string($data['status'])) {
            $data['status'] = strtolower($data['status']);
        }
        if (isset($data['currency']) && is_string($data['currency'])) {
            $data['currency'] = strtoupper($data['currency']);
        }

        return $data;
    }

    /**
     * Accept ISO-ish date strings and spreadsheet serial numbers. Anything
     * unparseable is passed through for the `date` rule to reject.
     */
    private function parseDate(mixed $value): mixed
    {
        if ($value === null) {
            return null;
        }

        if (is_int($value) || is_float($value)) {
            try {
                return CarbonImmutable::instance(ExcelDate::excelToDateTimeObject((float) $value))->format('Y-m-d H:i:s');
            } catch (Throwable) {
                return (string) $value;
            }
        }

        return (string) $value;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function isBlank(array $data): bool
    {
        foreach ($data as $value) {
            if ($value !== null) {
                return false;
            }
        }

        return true;
    }

    private function error(int $row, string $message): void
    {
        $this->errors[$row] ??= ['row' => $row, 'errors' => []];
        $this->errors[$row]['errors'][] = $message;
    }

    private function warn(int $row, string $message): void
    {
        $this->warnings[$row] ??= ['row' => $row, 'warnings' => []];
        $this->warnings[$row]['warnings'][] = $message;
    }
}
