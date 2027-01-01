<?php

declare(strict_types=1);

namespace App\Domains\Catalog\Services;

use App\Domains\Approvals\Services\ApprovalService;
use App\Domains\Catalog\Models\Product;
use App\Domains\Catalog\Models\ProductOption;
use App\Domains\Catalog\Models\ProductVariant;
use App\Domains\Catalog\Observers\ProductObserver;
use App\Domains\Organizations\Enums\Permission;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\User;
use App\Domains\Organizations\Services\TokenAbilities;
use App\Domains\Platform\Exceptions\InvalidStateException;
use App\Domains\Platform\Services\FileStorageService;
use App\Domains\Purchasing\Models\ProductSupplier;
use App\Domains\Purchasing\Models\Supplier;
use App\Domains\Purchasing\Models\SupplierPriceHistory;
use App\Domains\Stock\Models\StockAdjustment;
use App\Domains\Stock\Services\ProductLocationStockService;
use App\Domains\Stock\Services\WarehouseAccessService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * Persistence + media handling for products.
 *
 * Extracted from the Inventory\ProductController store/update god-methods
 * (P2-8): currency-map normalisation, base64 image validation/upload, and the
 * option/variant sync transaction all live here. The controller keeps request
 * validation, the plugin hooks, and the response; it hands a validated array to
 * create()/update() and gets back the persisted Product.
 */
final class ProductService
{
    /**
     * Why a product or variant edit may not set on-hand stock.
     */
    public const STOCK_EDIT_MESSAGE = 'On-hand stock cannot be set by editing the product. Record a stock adjustment instead (POST /api/v1/stock-adjustments, or the variant\'s adjust-stock endpoint), so the change is locked, audited and kept in step with location bins and approvals.';

    /**
     * Ledger type of the row that records a new product's or variant's
     * starting stock.
     */
    public const OPENING_STOCK_TYPE = 'opening_stock';

    /**
     * Why a new variant on an existing product may not carry opening stock
     * for this user.
     */
    public const VARIANT_OPENING_STOCK_PERMISSION_MESSAGE = 'Opening stock on a new variant needs the manage_stock permission. Create the variant with 0 stock and ask someone who manages stock to adjust it.';

    public const VARIANT_OPENING_STOCK_APPROVAL_MESSAGE = 'Opening stock on a new variant needs approval under this organization\'s stock adjustment rules. Create the variant with 0 stock, then submit a stock adjustment for approval.';

    /**
     * Why a product cannot start selling by variant: its own stock would be
     * ignored from then on, with no ledger row to say where it went.
     */
    public const PRODUCT_HOLDS_STOCK_MESSAGE = 'This product holds stock of its own (on hand, in a location or reserved). Bring it to zero with a stock adjustment before selling it by variant.';

    public const PRODUCT_HOLDS_STOCK = 'product_holds_stock';

    /**
     * Why a variant cannot be removed from the product or variants turned
     * off: its stock would stop counting, with no ledger row.
     */
    public const VARIANT_HOLDS_STOCK_MESSAGE = 'Variant :variant still holds stock (on hand, in a location or reserved). Bring it to zero with a stock adjustment before removing it or turning variants off.';

    public const VARIANT_HOLDS_STOCK = 'variant_holds_stock';

    /**
     * Why a product's tracking type cannot change: its stock, serials and
     * batches were booked under the old type.
     */
    public const TRACKING_LOCKED_MESSAGE = 'The tracking type cannot change while the product has stock or serial or batch records.';

    public const TRACKING_LOCKED = 'tracking_locked';

    /**
     * Create a product (plus its options/variants) from validated data.
     *
     * A warehouse-restricted user may only place the product, and book its
     * opening stock, in a location of one of their warehouses.
     *
     * @param  array<string, mixed>  $data
     *
     * @throws AuthorizationException
     */
    public function create(array $data): Product
    {
        if (array_key_exists('location_id', $data) && $data['location_id'] !== null && $data['location_id'] !== '') {
            $this->authorizeLocation((int) $data['location_id']);
        }

        $data = $this->normaliseCurrencies($data);
        $data = $this->processStoreImages($data);

        $options = $data['options'] ?? [];
        $variants = $data['variants'] ?? [];
        $syncSuppliers = array_key_exists('suppliers', $data);
        $suppliers = $data['suppliers'] ?? [];
        unset($data['options'], $data['variants'], $data['suppliers']);

        try {
            return DB::transaction(function () use ($data, $options, $variants, $syncSuppliers, $suppliers) {
                $product = Product::create($data);
                $this->recordOpeningStock($product);

                if ($syncSuppliers) {
                    $this->syncSuppliers($product, $suppliers);
                }

                if ($product->has_variants && ! empty($options)) {
                    foreach ($options as $index => $optionData) {
                        ProductOption::create([
                            'product_id' => $product->id,
                            'name' => $optionData['name'],
                            'values' => $optionData['values'],
                            'position' => $index,
                        ]);
                    }

                    foreach ($variants as $index => $variantData) {
                        $this->recordOpeningVariantStock(ProductVariant::create($this->variantPayload($product, $variantData, $index)));
                    }
                }

                return $product;
            });
        } catch (\Throwable $exception) {
            $this->cleanupImages($data['image_disks'] ?? []);
            throw $exception;
        }
    }

    /**
     * Update a product (plus its options/variants) from validated data.
     *
     * Moving the product's primary location (where receipts and returns are
     * booked) needs a warehouse-restricted user to have access to both the
     * current and the new location.
     *
     * Where the stock lives must not change while units are on the side that
     * would stop counting: a product cannot start selling by variant while
     * it holds stock of its own, and an active variant cannot be retired
     * (left out of the variants sent, or variants turned off) while it holds
     * stock. Zero-stock changes go through.
     *
     * The tracking type cannot change while the product holds units
     * (Product::holdsTrackedUnits()). Sending the current type again is not
     * a change: the web form resubmits it on every save.
     *
     * @param  array<string, mixed>  $data
     *
     * @throws AuthorizationException
     * @throws InvalidStateException when the change would hide stock (PRODUCT_HOLDS_STOCK, VARIANT_HOLDS_STOCK)
     *                               or the product holding units would change tracking type (TRACKING_LOCKED)
     */
    public function update(Product $product, array $data): Product
    {
        if (array_key_exists('location_id', $data)) {
            $newLocation = $data['location_id'] === null || $data['location_id'] === '' ? null : (int) $data['location_id'];
            $oldLocation = $product->location_id === null ? null : (int) $product->location_id;

            if ($newLocation !== $oldLocation) {
                if ($oldLocation !== null) {
                    $this->authorizeLocation($oldLocation);
                }
                $this->authorizeLocation($newLocation);
            }
        }

        $oldImages = $product->images ?? [];
        $oldDisks = $product->image_disks ?? [];
        unset($data['image_disks']);
        if (isset($data['images'])) {
            $data = $this->processUpdateImages($product, $data);
        }

        // Sync options and variants only when the caller actually sends that
        // specific key, and independently of each other: a partial update
        // carrying only `options` must not wipe the variants (and vice versa),
        // while the web edit form — which always submits both — keeps its
        // replace-on-save behaviour. An empty array for a present key is a
        // deliberate "clear these".
        $syncOptions = array_key_exists('options', $data);
        $syncVariants = array_key_exists('variants', $data);
        $disablingVariants = array_key_exists('has_variants', $data) && ! $data['has_variants'];
        $options = $data['options'] ?? [];
        $variants = $data['variants'] ?? [];
        // Supplier links follow the same rule: only a present `suppliers` key
        // re-syncs them (an empty array unlinks all); an API partial update
        // that omits it leaves the links alone.
        $syncSuppliers = array_key_exists('suppliers', $data);
        $suppliers = $data['suppliers'] ?? [];
        // On-hand stock is never written by an edit: it moves only through
        // the audited ledger (adjustments, orders, receipts, transfers). The
        // request layers reject or drop it; this is the backstop for every
        // surface, including plugin filters that add it back.
        unset($data['options'], $data['variants'], $data['suppliers'], $data['stock']);

        // An edit that can change where the product's stock lives (variants
        // on or off, variants added or removed).
        $touchesVariantMode = $syncVariants || array_key_exists('has_variants', $data);

        // An edit that sends a tracking type other than the current one.
        $requestedTracking = null;
        if (array_key_exists('tracking_type', $data)) {
            $requestedTracking = $data['tracking_type'] instanceof \BackedEnum ? $data['tracking_type']->value : $data['tracking_type'];
        }
        $changesTracking = $requestedTracking !== null && $requestedTracking !== $product->tracking_type?->value;

        try {
            DB::transaction(function () use ($product, $data, $options, $variants, $syncOptions, $syncVariants, $disablingVariants, $syncSuppliers, $suppliers, $touchesVariantMode, $changesTracking, $requestedTracking) {
                if ($changesTracking) {
                    // Hold the product row, as stock adjustments do, and
                    // check the locked row so no receipt lands in between.
                    $locked = Product::withoutGlobalScopes()->whereKey($product->id)->lockForUpdate()->firstOrFail();
                    if ($requestedTracking !== $locked->tracking_type?->value && $locked->holdsTrackedUnits()) {
                        throw new InvalidStateException(__(self::TRACKING_LOCKED_MESSAGE), self::TRACKING_LOCKED);
                    }
                }

                $wasOnVariants = false;
                if ($touchesVariantMode) {
                    // Hold the product row, as stock adjustments do, so no
                    // product or variant stock moves while this is checked.
                    Product::withoutGlobalScopes()->whereKey($product->id)->lockForUpdate()->first();
                    $wasOnVariants = $product->stocksOnVariants();
                }

                $product->update($data);

                // An edit that only touched options, variants or suppliers leaves
                // the product row unchanged; it is still a product edit.
                app(ProductObserver::class)->announceUpdate($product);

                if ($syncSuppliers) {
                    $this->syncSuppliers($product, $suppliers);
                }

                if ($disablingVariants) {
                    // Variants explicitly turned off: clear the options and retire
                    // the variants (a variant with stock or history is kept,
                    // deactivated, rather than deleted).
                    $product->options()->delete();
                    $this->retireVariants($product->variants()->pluck('id')->all());

                    return;
                }

                if ($product->has_variants) {
                    if ($syncOptions) {
                        $this->syncOptions($product, $options);
                    }

                    if ($syncVariants) {
                        $this->syncVariants($product, $variants);
                    }
                }

                // The product now keeps its stock on variants: its own stock
                // would be ignored from here on, so it must hold none.
                if ($touchesVariantMode && ! $wasOnVariants && $product->stocksOnVariants()) {
                    $this->assertProductHoldsNoStock($product);
                }
            });
        } catch (\Throwable $exception) {
            $this->cleanupImages(array_diff_key($data['image_disks'] ?? [], array_flip($oldImages)));
            throw $exception;
        }

        if (isset($data['images'])) {
            $removed = [];
            foreach (array_diff($oldImages, $data['images']) as $path) {
                // Duplicated products share their existing files. Keep those
                // files until no other product references them.
                if (! Product::withoutGlobalScopes()->where('organization_id', $product->organization_id)
                    ->where('id', '!=', $product->id)->whereJsonContains('images', $path)->exists()) {
                    $removed[$path] = $oldDisks[$path] ?? 'public';
                }
            }
            $this->cleanupImages($removed);
        }

        return $product;
    }

    /**
     * Record a newly created product's starting stock as a ledger row
     * (0 -> stock) and seed its primary location bin with it, so the opening
     * quantity is audited and binned like every other movement. No-op for a
     * product created with no stock.
     *
     * Call right after creating the product, inside the same transaction.
     * The row is attributed to $actor, falling back to the signed-in user;
     * with neither (a console seeder) only the bin is seeded. A
     * warehouse-restricted user may only book it into one of their
     * warehouses (stock with no location belongs to none).
     *
     * $locationAuthorized is for callers that have already authorized this
     * product's location for $actor themselves (the product import does, per
     * row, against warehouse ids it looks up once per file); every other
     * caller leaves it false so the location is checked here.
     *
     * @throws AuthorizationException
     */
    public function recordOpeningStock(Product $product, ?User $actor = null, bool $locationAuthorized = false): void
    {
        $quantity = (int) $product->stock;
        if ($quantity <= 0) {
            return;
        }

        if (! $locationAuthorized) {
            $this->authorizeLocation($product->location_id === null ? null : (int) $product->location_id, $actor);
        }

        $userId = $actor?->id ?? auth()->id();
        if ($userId !== null) {
            StockAdjustment::create([
                'organization_id' => $product->organization_id,
                'product_id' => $product->id,
                'location_id' => $product->location_id,
                'user_id' => $userId,
                'type' => self::OPENING_STOCK_TYPE,
                'quantity_before' => 0,
                'quantity_after' => $quantity,
                'adjustment_quantity' => $quantity,
                'reason' => 'Opening stock',
            ]);
        }

        app(ProductLocationStockService::class)->ensureBinned($product);
    }

    /**
     * Record a newly created variant's starting stock as a ledger row
     * (0 -> stock). Variant bins are seeded by its observer, at the parent
     * product's primary location. Same attribution and warehouse rules as
     * recordOpeningStock().
     *
     * @throws AuthorizationException
     */
    public function recordOpeningVariantStock(ProductVariant $variant, ?User $actor = null): void
    {
        $quantity = (int) $variant->stock;
        $userId = $actor?->id ?? auth()->id();
        if ($quantity <= 0 || $userId === null) {
            return;
        }

        $locationId = Product::withoutGlobalScopes()->withTrashed()->whereKey($variant->product_id)->value('location_id');
        $this->authorizeLocation($locationId === null ? null : (int) $locationId, $actor);

        StockAdjustment::create([
            'organization_id' => $variant->organization_id,
            'product_id' => $variant->product_id,
            'product_variant_id' => $variant->id,
            'user_id' => $userId,
            'type' => self::OPENING_STOCK_TYPE,
            'quantity_before' => 0,
            'quantity_after' => $quantity,
            'adjustment_quantity' => $quantity,
            'reason' => 'Opening stock',
        ]);
    }

    /**
     * Guard opening stock on a new variant of an existing product. It raises
     * the product's on-hand like a stock adjustment, so it needs manage_stock
     * (for an API token, the manage_stock ability too) and is refused when
     * the organization's approval rules would hold the same adjustment for
     * approval. $field names the input the refusal is reported against. The
     * acting user is $actor, else the signed-in user; a system caller with
     * neither is not narrowed. Call inside the transaction that creates the
     * variant, before recording its opening stock. Both refusals are field
     * errors on $field, so a form keeps the user's input.
     *
     * @throws ValidationException without manage_stock, or when the stock would need approval
     */
    public function authorizeNewVariantStock(Product $product, ProductVariant $variant, string $field, ?User $actor = null): void
    {
        $quantity = (int) $variant->stock;
        $user = $actor ?? auth()->user();
        if ($quantity <= 0 || ! $user instanceof User) {
            return;
        }

        $ability = Permission::MANAGE_STOCK->value;
        if (! $user->hasPermission($ability) || ! TokenAbilities::tokenAllows($user->currentAccessToken())($ability)) {
            throw ValidationException::withMessages([$field => self::VARIANT_OPENING_STOCK_PERMISSION_MESSAGE]);
        }

        if (app(ApprovalService::class)->stockAdjustmentNeedsApproval($product, $variant, $quantity)) {
            throw ValidationException::withMessages([$field => self::VARIANT_OPENING_STOCK_APPROVAL_MESSAGE]);
        }
    }

    /**
     * Refuse a location outside the acting user's warehouses. The acting user
     * is $actor, else the signed-in user; with neither (a console or system
     * caller) nothing is narrowed.
     *
     * @throws AuthorizationException
     */
    private function authorizeLocation(?int $locationId, ?User $actor = null): void
    {
        $user = $actor ?? auth()->user();

        if ($user instanceof User) {
            app(WarehouseAccessService::class)->authorizeLocation($user, $locationId);
        }
    }

    /**
     * Replace a product's supplier links with the given rows.
     *
     * Each row: supplier_id, supplier_sku?, cost_price?, cost_currency?,
     * lead_time_days?, minimum_order_quantity?, is_primary?. Exactly one
     * resulting link is primary: the first row flagged is_primary, or the
     * first row when none is. Every supplier must belong to the product's
     * organization (callers validate this too; this is the backstop for
     * surfaces that don't). A cost that is new or differs from the stored one
     * (in amount or currency) is written to the supplier price history.
     *
     * The cost is in cost_currency when the row gives one; otherwise an
     * existing link keeps the currency it has and a new link takes the
     * supplier's currency (else the organization's). So a supplier that
     * changes its currency later does not re-denominate costs already
     * entered for it.
     *
     * @param  array<int, array<string, mixed>>  $rows
     *
     * @throws InvalidArgumentException when a supplier is not in the product's organization
     */
    public function syncSuppliers(Product $product, array $rows): void
    {
        $rows = array_values(array_filter($rows, fn ($row) => is_array($row) && ! empty($row['supplier_id'])));
        $ids = array_map(fn ($row) => (int) $row['supplier_id'], $rows);

        $ownCurrencies = Supplier::withoutGlobalScopes()
            ->where('organization_id', $product->organization_id)
            ->whereNull('deleted_at')
            ->whereIn('id', $ids)
            ->pluck('currency', 'id');
        $ownIds = $ownCurrencies->keys()->map(fn ($id) => (int) $id)->all();

        if (count(array_diff($ids, $ownIds)) > 0) {
            throw new InvalidArgumentException('One or more suppliers do not belong to this organization.');
        }

        $primaryIndex = 0;
        foreach ($rows as $index => $row) {
            if (filter_var($row['is_primary'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
                $primaryIndex = $index;
                break;
            }
        }

        $existing = DB::table('product_supplier')
            ->where('product_id', $product->id)
            ->get(['supplier_id', 'cost_price', 'cost_currency'])
            ->keyBy('supplier_id');
        $organizationCurrency = null;

        $blankToNull = fn ($value) => ($value === null || $value === '') ? null : $value;

        $sync = [];
        foreach ($rows as $index => $row) {
            $supplierId = (int) $row['supplier_id'];
            $cost = $blankToNull($row['cost_price'] ?? null);
            $cost = $cost === null ? null : round((float) $cost, 2);
            $leadTime = $blankToNull($row['lead_time_days'] ?? null);
            $moq = $blankToNull($row['minimum_order_quantity'] ?? null);

            $previous = $existing->get($supplierId);
            $currency = ProductSupplier::normalizeCurrency($row['cost_currency'] ?? null)
                ?? ProductSupplier::normalizeCurrency($previous?->cost_currency)
                ?? ProductSupplier::normalizeCurrency($ownCurrencies->get($supplierId))
                ?? ($organizationCurrency ??= Organization::currencyFor((int) $product->organization_id));

            $sync[$supplierId] = [
                'supplier_sku' => $blankToNull($row['supplier_sku'] ?? null),
                'cost_price' => $cost,
                'cost_currency' => $currency,
                'lead_time_days' => $leadTime === null ? null : (int) $leadTime,
                'minimum_order_quantity' => $moq === null ? null : (int) $moq,
                'is_primary' => $index === $primaryIndex,
            ];

            $changed = $previous === null
                || $previous->cost_price === null
                || round((float) $previous->cost_price, 2) !== $cost
                || ProductSupplier::normalizeCurrency($previous->cost_currency) !== $currency;

            if ($cost !== null && $changed) {
                SupplierPriceHistory::record($product, $supplierId, $cost, SupplierPriceHistory::SOURCE_SUPPLIER_LINK, currency: ['currency' => $currency]);
            }
        }

        $product->suppliers()->sync($sync);
        $product->unsetRelation('suppliers');
    }

    /**
     * Make one supplier the product's primary supplier, creating or updating
     * that link while keeping the product's other supplier links (demoted).
     * Null/blank attributes leave the stored value unchanged. Used by the
     * product import, which only knows about the primary supplier.
     *
     * @param  array{supplier_sku?: string|null, cost_price?: float|int|string|null, cost_currency?: string|null, lead_time_days?: int|null}  $attributes
     */
    public function setPrimarySupplier(Product $product, int $supplierId, array $attributes = []): void
    {
        $rows = DB::table('product_supplier')
            ->where('product_id', $product->id)
            ->orderBy('id')
            ->get()
            ->map(fn ($link) => [
                'supplier_id' => (int) $link->supplier_id,
                'supplier_sku' => $link->supplier_sku,
                'cost_price' => $link->cost_price,
                'cost_currency' => $link->cost_currency,
                'lead_time_days' => $link->lead_time_days,
                'minimum_order_quantity' => $link->minimum_order_quantity,
                'is_primary' => false,
            ])
            ->keyBy('supplier_id')
            ->all();

        $row = $rows[$supplierId] ?? ['supplier_id' => $supplierId];
        foreach (['supplier_sku', 'cost_price', 'cost_currency', 'lead_time_days'] as $key) {
            if (isset($attributes[$key]) && $attributes[$key] !== '') {
                $row[$key] = $attributes[$key];
            }
        }
        $row['is_primary'] = true;

        unset($rows[$supplierId]);

        $this->syncSuppliers($product, array_merge([$row], array_values($rows)));
    }

    /**
     * Convert the price_in_currencies list-of-pairs into a {currency: price} map.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function normaliseCurrencies(array $data): array
    {
        if (! empty($data['price_in_currencies'])) {
            $currencies = [];
            foreach ($data['price_in_currencies'] as $currencyPrice) {
                $currencies[$currencyPrice['currency']] = $currencyPrice['price'];
            }
            $data['price_in_currencies'] = $currencies;
        }

        return $data;
    }

    private function processStoreImages(array $data): array
    {
        if (empty($data['images'])) {
            unset($data['image_disks']);

            return $data;
        }

        return $this->processImages($data);
    }

    private function processUpdateImages(Product $product, array $data): array
    {
        return $this->processImages($data, $product);
    }

    /** Keep only this product's existing images; never trust a client disk/path. */
    private function processImages(array $data, ?Product $product = null): array
    {
        $paths = [];
        $disks = [];
        $uploaded = [];
        $oldImages = $product?->images ?? [];
        $oldUrls = $product?->image_urls ?? [];
        $disk = app(FileStorageService::class)->uploadsDisk('public');

        try {
            foreach ($data['images'] as $image) {
                $preview = $image['preview'] ?? '';
                if (str_starts_with($preview, 'data:image/')) {
                    try {
                        $this->validateBase64Image($preview);
                    } catch (InvalidArgumentException $invalid) {
                        // Bad input, not a server fault: a field error.
                        throw ValidationException::withMessages(['images' => $invalid->getMessage()]);
                    }
                    $content = base64_decode(substr($preview, strpos($preview, ',') + 1));
                    $path = 'products/'.Str::uuid().'.'.$this->getImageExtensionFromBase64($preview);
                    // Track before writing: a timed-out upload may have reached S3.
                    $uploaded[$path] = $disk;
                    if (! Storage::disk($disk)->put($path, $content, ['visibility' => $disk === 'public' ? 'public' : 'private'])) {
                        throw new \RuntimeException('The product image could not be stored.');
                    }
                    $paths[] = $path;
                    $disks[$path] = $disk;
                } elseif ($product !== null && isset($image['url'])) {
                    $url = $image['url'];
                    $index = array_search($url, $oldUrls, true);
                    if ($index === false) {
                        $index = array_search($url, $product->imageUrls(api: true), true);
                    }
                    // Accept the previous UI's local URLs during a rolling update.
                    if ($index === false) {
                        $index = array_search(str_starts_with($url, '/storage/') ? substr($url, 9) : $url, $oldImages, true);
                    }
                    if ($index === false) {
                        throw ValidationException::withMessages(['images' => 'The selected image does not belong to this product.']);
                    }
                    $path = $oldImages[$index];
                    $paths[] = $path;
                    $disks[$path] = $product->image_disks[$path] ?? 'public';
                }
            }
        } catch (\Throwable $exception) {
            $this->cleanupImages($uploaded);
            throw $exception;
        }

        $data['images'] = $paths;
        $data['image_disks'] = $disks;
        $data['thumbnail'] = $paths[0] ?? null;

        return $data;
    }

    /** Best effort after a failure: never replace the original exception. */
    private function cleanupImages(array $images): void
    {
        foreach ($images as $path => $disk) {
            try {
                if (Storage::disk($disk)->delete($path)) {
                    continue;
                }
            } catch (\Throwable) {
            }
            Log::warning('Could not remove an unused product image.', ['disk' => $disk, 'path' => $path]);
        }
    }

    /**
     * @param  array<string, mixed>  $variantData
     * @return array<string, mixed>
     */
    private function variantPayload(Product $product, array $variantData, int $index): array
    {
        return [
            'product_id' => $product->id,
            'organization_id' => $product->organization_id,
            'sku' => $variantData['sku'] ?? null,
            'barcode' => $variantData['barcode'] ?? null,
            'title' => $variantData['title'] ?? implode(' / ', array_values($variantData['option_values'])),
            'option_values' => $variantData['option_values'],
            'price' => $variantData['price'] ?? null,
            'purchase_price' => $variantData['purchase_price'] ?? null,
            'stock' => $variantData['stock'] ?? 0,
            'min_stock' => $variantData['min_stock'] ?? 0,
            'is_active' => $variantData['is_active'] ?? true,
            'position' => $index,
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $options
     */
    private function syncOptions(Product $product, array $options): void
    {
        $existingOptionIds = $product->options()->pluck('id')->toArray();
        $incomingOptionIds = [];

        foreach ($options as $index => $optionData) {
            if (! empty($optionData['id'])) {
                $option = ProductOption::find($optionData['id']);
                if ($option && $option->product_id === $product->id) {
                    $option->update([
                        'name' => $optionData['name'],
                        'values' => $optionData['values'],
                        'position' => $index,
                    ]);
                    $incomingOptionIds[] = $optionData['id'];
                }
            } else {
                $option = ProductOption::create([
                    'product_id' => $product->id,
                    'name' => $optionData['name'],
                    'values' => $optionData['values'],
                    'position' => $index,
                ]);
                $incomingOptionIds[] = $option->id;
            }
        }

        $optionsToDelete = array_diff($existingOptionIds, $incomingOptionIds);
        if (! empty($optionsToDelete)) {
            ProductOption::whereIn('id', $optionsToDelete)->delete();
        }
    }

    /**
     * Sync a product's variants to the incoming rows without churning ids.
     *
     * Order, purchase order and return lines reference variants by id and a
     * variant's stock lives on its row, so an existing variant must be
     * updated in place, never recreated. Each incoming row resolves to an
     * existing variant by, in order: its `id`; its SKU; its exact option
     * combination. Only a row that matches nothing creates a variant (with an
     * opening-stock ledger row). Stock is never written to an existing
     * variant here: it moves only through the ledger.
     *
     * A row with an `id` replaces the variant's fields (the web form sends
     * them all); a row matched by SKU or options only overwrites the fields
     * it carries, so a partial API row cannot blank the SKU or price.
     *
     * Existing variants absent from the payload are retired: deactivated when
     * they hold stock or are referenced, soft-deleted otherwise.
     *
     * @param  array<int, array<string, mixed>>  $variants
     */
    private function syncVariants(Product $product, array $variants): void
    {
        /** @var Collection<int, ProductVariant> $unclaimed */
        $unclaimed = $product->variants()->get()->keyBy('id');
        $existingVariantIds = $unclaimed->keys()->all();
        $incomingVariantIds = [];

        foreach ($variants as $index => $variantData) {
            $variantPayload = $this->variantPayload($product, $variantData, $index);

            if (! empty($variantData['id'])) {
                $variant = $unclaimed->get((int) $variantData['id']);
                if ($variant !== null) {
                    // An existing variant's stock moves only through the
                    // ledger (adjust-stock), never from the edit form.
                    unset($variantPayload['stock']);
                    // A row that does not say keeps the variant's state; it
                    // is not reactivated by default.
                    if (! array_key_exists('is_active', $variantData)) {
                        unset($variantPayload['is_active']);
                    }
                    $this->assertDeactivationHidesNoStock($variant, $variantPayload);
                    $variant->update($variantPayload);
                    $unclaimed->forget($variant->id);
                    $incomingVariantIds[] = $variant->id;
                }

                continue;
            }

            $match = $this->matchExistingVariant($unclaimed, $variantData);

            if ($match !== null) {
                $fields = array_intersect_key($variantPayload, $variantData);
                unset($fields['stock']);
                $this->assertDeactivationHidesNoStock($match, $fields);
                $match->update($fields + [
                    'option_values' => $variantPayload['option_values'],
                    'title' => $variantPayload['title'],
                    'position' => $variantPayload['position'],
                ]);
                $unclaimed->forget($match->id);
                $incomingVariantIds[] = $match->id;

                continue;
            }

            $variant = ProductVariant::create($variantPayload);
            $this->authorizeNewVariantStock($product, $variant, "variants.{$index}.stock");
            $this->recordOpeningVariantStock($variant);
            $incomingVariantIds[] = $variant->id;
        }

        $this->retireVariants(array_values(array_diff($existingVariantIds, $incomingVariantIds)));
    }

    /**
     * Find the not-yet-claimed existing variant an id-less row refers to: the
     * one with the same SKU, else the one with exactly the same option
     * combination (same option names, same values, order ignored).
     *
     * @param  Collection<int, ProductVariant>  $unclaimed
     * @param  array<string, mixed>  $variantData
     */
    private function matchExistingVariant($unclaimed, array $variantData): ?ProductVariant
    {
        $sku = trim((string) ($variantData['sku'] ?? ''));
        if ($sku !== '') {
            $bySku = $unclaimed->first(fn (ProductVariant $v) => $v->sku !== null && strcasecmp(trim($v->sku), $sku) === 0);
            if ($bySku !== null) {
                return $bySku;
            }
        }

        $wanted = $this->normaliseOptions($variantData['option_values'] ?? []);
        if ($wanted === []) {
            return null;
        }

        return $unclaimed->first(fn (ProductVariant $v) => $this->normaliseOptions($v->option_values ?? []) === $wanted);
    }

    /**
     * @param  array<string, mixed>  $options
     * @return array<string, string>
     */
    private function normaliseOptions(array $options): array
    {
        $normalised = [];
        foreach ($options as $name => $value) {
            $normalised[trim((string) $name)] = trim((string) $value);
        }
        ksort($normalised);

        return $normalised;
    }

    /**
     * Why a variant that holds stock cannot be deleted. Deactivating it is
     * refused as well (assertDeactivationHidesNoStock()), so this one does
     * not suggest it.
     */
    public const VARIANT_HOLDS_STOCK_DELETE_MESSAGE = 'This variant holds stock, so it cannot be deleted or deactivated. Move its stock or adjust it to zero first.';

    /**
     * Why a variant with no stock but with history cannot be deleted.
     */
    public const VARIANT_IN_USE_MESSAGE = 'This variant holds stock or is referenced by orders, purchase orders, returns or a pending stock adjustment, so it cannot be deleted. Deactivate it instead (set is_active to false).';

    /**
     * Of the given variants, those that must not be deleted: ones holding
     * stock (positive or negative), or referenced by an order, purchase order
     * or return line or a pending stock adjustment request.
     *
     * @param  array<int, int>  $variantIds
     * @return array<int, int>
     */
    public function variantIdsInUse(array $variantIds): array
    {
        if ($variantIds === []) {
            return [];
        }

        $referenced = collect(['order_items', 'purchase_order_items', 'return_order_items', 'stock_adjustment_requests', 'stock_transfer_items', 'stock_audit_items'])
            ->flatMap(fn (string $table) => DB::table($table)->whereIn('product_variant_id', $variantIds)->distinct()->pluck('product_variant_id'))
            ->map(fn ($id) => (int) $id)
            ->all();

        $stocked = ProductVariant::withTrashed()->whereIn('id', $variantIds)->where('stock', '!=', 0)->pluck('id')->map(fn ($id) => (int) $id)->all();

        return array_values(array_unique(array_merge($referenced, $stocked)));
    }

    /**
     * Remove variants from a product without losing what depends on them. A
     * variant that holds stock, or is referenced by an order, purchase order
     * or return line or a pending stock adjustment request, is deactivated
     * and kept, so its stock and history stay intact; any other variant is
     * soft-deleted.
     *
     * @param  array<int, int>  $variantIds
     */
    private function retireVariants(array $variantIds): void
    {
        if ($variantIds === []) {
            return;
        }

        $this->assertRetiredVariantsHoldNoStock($variantIds);

        $keep = $this->variantIdsInUse($variantIds);
        $delete = array_values(array_diff($variantIds, $keep));

        // Model by model, so each variant fires variant_updated or
        // variant_deleted.
        if ($keep !== []) {
            ProductVariant::query()->whereIn('id', $keep)->get()->each->update(['is_active' => false]);
        }
        if ($delete !== []) {
            ProductVariant::query()->whereIn('id', $delete)->get()->each->delete();
        }
    }

    /**
     * The product holds no stock of its own: nothing on hand, no non-zero
     * location bin and no active stock reservation on its plain stock.
     *
     * Call inside the transaction that moves the product onto variants (its
     * first variant), so a product whose own stock would stop counting is
     * refused and the change rolls back. Takes the product row lock.
     *
     * @throws InvalidStateException
     */
    public function assertProductHoldsNoStock(Product $product): void
    {
        $current = Product::withoutGlobalScopes()->whereKey($product->id)->lockForUpdate()->firstOrFail();

        $holdsStock = (int) $current->stock !== 0
            || $current->locationStocks()->withoutGlobalScopes()->where('quantity', '!=', 0)->exists()
            || $current->stockReservations()->withoutGlobalScopes()->active()->whereNull('product_variant_id')->exists();

        if ($holdsStock) {
            throw new InvalidStateException(__(self::PRODUCT_HOLDS_STOCK_MESSAGE), self::PRODUCT_HOLDS_STOCK);
        }
    }

    /**
     * The form field a refused edit belongs to: tracking_type for a refused
     * tracking type change; for a refused variant mode change, has_variants
     * when the request switched it on, otherwise variants (the list that
     * was sent, or the variants hiding stock).
     *
     * @param  bool  $wasFlagged  has_variants before the update
     * @param  array<string, mixed>  $data  the update payload
     */
    public static function variantModeErrorField(InvalidStateException $e, bool $wasFlagged, array $data): string
    {
        if ($e->errorCode === self::TRACKING_LOCKED) {
            return 'tracking_type';
        }

        $switchedOn = ! $wasFlagged
            && array_key_exists('has_variants', $data)
            && filter_var($data['has_variants'], FILTER_VALIDATE_BOOLEAN);

        return $e->errorCode === self::PRODUCT_HOLDS_STOCK && $switchedOn ? 'has_variants' : 'variants';
    }

    /**
     * Deactivating a variant (in the product edit or through the single
     * variant update) takes its stock out of the product's count, the same
     * as retiring it: refuse it while the variant holds stock.
     *
     * @param  array<string, mixed>  $changes  the fields about to be written
     *
     * @throws InvalidStateException
     */
    public function assertDeactivationHidesNoStock(ProductVariant $variant, array $changes): void
    {
        if ($variant->is_active && array_key_exists('is_active', $changes) && ! $changes['is_active']) {
            $this->assertRetiredVariantsHoldNoStock([(int) $variant->id]);
        }
    }

    /**
     * Of the variants about to be retired, the active ones count towards the
     * product's stock; refuse when one of them holds stock, a non-zero
     * location bin or an active reservation. An already inactive variant
     * counts for nothing, so retiring it again changes nothing.
     *
     * @param  array<int, int>  $variantIds
     *
     * @throws InvalidStateException
     */
    private function assertRetiredVariantsHoldNoStock(array $variantIds): void
    {
        $variants = ProductVariant::query()->whereIn('id', $variantIds)->where('is_active', true)->orderBy('id')->get();

        foreach ($variants as $variant) {
            $holdsStock = (int) $variant->stock !== 0
                || $variant->locationStocks()->withoutGlobalScopes()->where('quantity', '!=', 0)->exists()
                || $variant->stockReservations()->withoutGlobalScopes()->active()->exists();

            if ($holdsStock) {
                throw new InvalidStateException(
                    __(self::VARIANT_HOLDS_STOCK_MESSAGE, ['variant' => $variant->sku ?: $variant->title]),
                    self::VARIANT_HOLDS_STOCK,
                );
            }
        }
    }

    /**
     * Map a base64 data-URL's mime type to a file extension.
     */
    private function getImageExtensionFromBase64(string $base64): string
    {
        $mimeType = substr($base64, 5, strpos($base64, ';') - 5);

        return match ($mimeType) {
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            'image/gif' => 'gif',
            'image/webp' => 'webp',
            default => 'jpg',
        };
    }

    /**
     * Validate base64 image data: format, size (5 MB), real image content,
     * mime type, and dimensions (4096²). Throws on any failure.
     *
     * @throws InvalidArgumentException
     */
    private function validateBase64Image(string $base64Data): bool
    {
        if (! preg_match('/^data:image\/(jpeg|jpg|png|gif|webp);base64,/', $base64Data)) {
            throw new InvalidArgumentException(__('Invalid image format. Only JPEG, PNG, GIF, and WebP are allowed.'));
        }

        $base64Content = substr($base64Data, strpos($base64Data, ',') + 1);
        $imageContent = base64_decode($base64Content, true);

        if ($imageContent === false) {
            throw new InvalidArgumentException(__('Invalid base64 encoding.'));
        }

        $maxSize = 5 * 1024 * 1024;
        if (strlen($imageContent) > $maxSize) {
            throw new InvalidArgumentException(__('Image size must be less than 5MB.'));
        }

        $imageInfo = @getimagesizefromstring($imageContent);
        if ($imageInfo === false) {
            throw new InvalidArgumentException(__('Invalid image data. File does not appear to be a valid image.'));
        }

        $allowedMimes = [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_GIF, IMAGETYPE_WEBP];
        if (! in_array($imageInfo[2], $allowedMimes)) {
            throw new InvalidArgumentException(__('Invalid image type. Only JPEG, PNG, GIF, and WebP are allowed.'));
        }

        $maxDimension = 4096;
        if ($imageInfo[0] > $maxDimension || $imageInfo[1] > $maxDimension) {
            throw new InvalidArgumentException(__('Image dimensions must not exceed :size x :size pixels.', ['size' => $maxDimension]));
        }

        return true;
    }
}
