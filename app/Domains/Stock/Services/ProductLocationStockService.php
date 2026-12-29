<?php

declare(strict_types=1);

namespace App\Domains\Stock\Services;

use App\Domains\Catalog\Models\Product;
use App\Domains\Catalog\Models\ProductVariant;
use App\Domains\Organizations\Models\User;
use App\Domains\Stock\Exceptions\InsufficientStockException;
use App\Domains\Stock\Models\ProductLocation;
use App\Domains\Stock\Models\ProductLocationStock;
use App\Domains\Stock\Models\VariantLocationStock;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Reads the per-location on-hand breakdown behind products.stock, and can
 * (re)seed it from the products' assigned locations.
 *
 * Supports product and variant balances independently. Callers hold the
 * stock target row lock while writing; this service never changes totals.
 */
final class ProductLocationStockService
{
    /**
     * On-hand quantity of a product at a single location (0 if unbinned there).
     *
     * @api
     */
    public function quantityAt(Product|ProductVariant $product, int $locationId): int
    {
        return (int) ($this->bins($product)
            ->where('location_id', $locationId)
            ->value('quantity') ?? 0);
    }

    /**
     * What a product holds at one location, counting a product that has never
     * been binned as holding its whole stock at its primary location (which
     * is what ensureBinned() would seed). Use this, not quantityAt(), when
     * the answer feeds a write that will bin the product.
     *
     * @api
     */
    public function onHandAt(Product|ProductVariant $product, int $locationId): int
    {
        $binned = $this->bins($product)->exists();

        if (! $binned) {
            return $this->primaryLocation($product) === $locationId ? (int) $product->stock : 0;
        }

        return $this->quantityAt($product, $locationId);
    }

    /**
     * The product's on-hand quantity per location, richest first, with the
     * location eager-loaded for display. Given a viewer, only the bins in
     * warehouses they may access are returned.
     *
     * @return Collection<int, ProductLocationStock|VariantLocationStock>
     *
     * @api
     */
    public function breakdown(Product|ProductVariant $product, ?User $viewer = null): Collection
    {
        return $this->bins($product)
            ->with('location.warehouse:id,name,code')
            ->when($viewer, fn ($q) => app(WarehouseAccessService::class)->scopeByLocation($q, $viewer, 'location_id'))
            ->orderByDesc('quantity')
            ->get();
    }

    /**
     * Total quantity assigned to locations for a product. Equals
     * $product->stock once every unit has been binned; less if some stock is
     * still unassigned.
     *
     * @api
     */
    public function totalAssigned(Product|ProductVariant $product): int
    {
        return (int) $this->bins($product)
            ->sum('quantity');
    }

    /**
     * Move quantity of a product from one location bin to another. The total
     * (products.stock) is unchanged — only the per-location breakdown shifts.
     *
     * The source bin must hold at least $quantity. A product that has never
     * been binned is lazily seeded at its assigned location first (from its
     * current stock), so a transfer of a single-location product behaves
     * exactly like the pre-per-location global check.
     *
     * Must run inside a transaction that already holds a row lock on the
     * product, so concurrent transfers of the same product serialize.
     *
     * @throws \RuntimeException when the source bin is short
     *
     * @api
     */
    public function move(Product|ProductVariant $product, int $fromLocationId, int $toLocationId, int $quantity): void
    {
        if ($quantity <= 0) {
            return;
        }

        $this->assertLocation($product, $fromLocationId);
        $this->assertLocation($product, $toLocationId);
        $this->ensureBinned($product);

        $fromRow = $this->bins($product)
            ->where('location_id', $fromLocationId)
            ->first();

        // Units reserved in the source bin stay where they are. A hold on
        // the product total does not pin units to any bin, so it does not
        // limit a move.
        $held = $this->reservations()->reservedAtLocation($this->productId($product), $fromLocationId, $this->variantId($product));
        $onHand = (int) ($fromRow->quantity ?? 0);
        $available = $onHand - $held;

        if ($available < $quantity) {
            throw new InsufficientStockException(
                "Insufficient stock at the source location for item {$product->id}: have "
                .($held > 0 ? max(0, $available)." available ({$onHand} on hand, {$held} reserved)" : (string) $onHand)
                .", transfer requires {$quantity}."
            );
        }

        $fromRow->decrement('quantity', $quantity);

        $toRow = $this->bins($product)->firstOrCreate(
            [$this->targetColumn($product) => $product->id, 'location_id' => $toLocationId],
            ['organization_id' => $product->organization_id, 'quantity' => 0],
        );
        $toRow->increment('quantity', $quantity);
    }

    /**
     * Deplete a product's bins to satisfy a decrement (a sale, a component
     * consumed). Bins in the highest-priority warehouse go first (warehouse
     * priority, higher first; a location with no warehouse counts as 0);
     * within equal priority the product's primary location drains first,
     * then the fullest bins. Keeps SUM(bins) in step with a falling
     * products.stock so a bin never claims more than exists.
     *
     * $preferWarehouseId (an order's fulfilling warehouse) puts that
     * warehouse's bins ahead of everything else, in the same order among
     * themselves; once they are empty the rest drain in the order above.
     * Null, or a warehouse holding none of the product, changes nothing.
     *
     * Best-effort: an unbinned product is lazily seeded from its assigned
     * location first; a product with no location is left alone (its stock has
     * no bins to move). Any shortfall beyond what the bins hold simply came
     * from unassigned stock. Call BEFORE decrementing products.stock so the
     * lazy seed reads the pre-decrement total.
     *
     * Units reserved in a bin (a bin hold, see StockReservationService) are
     * left in it: they are drawn only when $respectHolds is false (a physical
     * correction), and then only after every free unit, firing
     * reservation_shortfall for each bin left short. With holds respected, a
     * shortfall the free units cannot cover came from unassigned stock; the
     * caller's check against available stock guarantees there is enough of
     * it.
     *
     * With a restricted $actor, only their assigned warehouses' bins are
     * eligible and those free bins must cover the entire request. Unassigned
     * stock and bins outside their assignments are never fallback sources.
     *
     * Must run inside the caller's product-locked transaction.
     *
     * @api
     */
    public function consume(Product|ProductVariant $product, int $quantity, ?int $preferWarehouseId = null, bool $respectHolds = true, ?User $actor = null): void
    {
        if ($quantity <= 0) {
            return;
        }

        $this->ensureBinned($product);

        $bins = $this->bins($product)
            ->where('quantity', '>', 0)
            ->when($actor !== null, fn ($query) => app(WarehouseAccessService::class)->scopeByLocation($query, $actor, 'location_id'))
            // The fulfilling warehouse's bins first, when one is named.
            ->when($preferWarehouseId !== null, fn ($query) => $query->orderByRaw(
                'case when '.$this->bins($product)->getModel()->getTable().'.location_id in (select product_locations.id from product_locations where product_locations.warehouse_id = ?) then 0 else 1 end',
                [$preferWarehouseId],
            ))
            // Then the highest-priority warehouse, then the primary location,
            // then the fullest bins.
            ->orderByDesc(
                DB::table('product_locations')
                    ->leftJoin('warehouses', function ($join) {
                        $join->on('warehouses.id', '=', 'product_locations.warehouse_id')
                            ->whereNull('warehouses.deleted_at');
                    })
                    ->whereColumn('product_locations.id', $this->bins($product)->getModel()->getTable().'.location_id')
                    ->selectRaw('coalesce(max(warehouses.priority), 0)')
            )
            ->orderByRaw('location_id = ? desc', [$this->primaryLocation($product) ?? 0])
            ->orderByDesc('quantity')
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        $held = $this->reservations()->reservedByLocation($this->productId($product), $this->variantId($product));
        // A restricted actor cannot spend the organization's aggregate stock
        // when their own bins cannot cover it. Check before changing any bin;
        // a preferred warehouse is only an ordering hint, never authorization.
        if ($actor !== null && app(WarehouseAccessService::class)->isRestricted($actor)) {
            $available = $bins->sum(fn ($bin) => max(0, (int) $bin->quantity - ($respectHolds ? ($held[(int) $bin->location_id] ?? 0) : 0)));
            if ($available < $quantity) {
                throw new AuthorizationException('Your accessible warehouses do not contain enough available stock for this movement.');
            }
        }
        $remaining = $quantity;

        // Free units first, in fulfilment order.
        foreach ($bins as $bin) {
            if ($remaining <= 0) {
                break;
            }

            $free = (int) $bin->quantity - ($held[(int) $bin->location_id] ?? 0);
            $take = min($remaining, max(0, $free));

            if ($take > 0) {
                $bin->decrement('quantity', $take);
                $remaining -= $take;
            }
        }

        if ($respectHolds || $remaining <= 0) {
            return;
        }

        // A physical correction: what is gone is gone, held or not.
        foreach ($bins as $bin) {
            if ($remaining <= 0) {
                break;
            }

            $take = min($remaining, (int) $bin->quantity);

            if ($take > 0) {
                $bin->decrement('quantity', $take);
                $remaining -= $take;
                $this->reservations()->reportShortfall($product instanceof ProductVariant ? $product->product : $product, $product instanceof ProductVariant ? $product : null, (int) $bin->location_id, (int) $bin->quantity);
            }
        }
    }

    private function reservations(): StockReservationService
    {
        return app(StockReservationService::class);
    }

    /**
     * Add received or returned units to a location bin (the product's primary
     * location by default), lazily creating it. Keeps SUM(bins) in step with a
     * rising products.stock. No-op when there is no location to receive into;
     * use receiveCounted() to learn whether anything was booked.
     *
     * Callers raise products.stock first (StockAdjustment::adjust) and then
     * book the units here, so a product that has never been binned is seeded
     * with its PRE-receipt on-hand (current total minus $quantity) before the
     * units are added. Without that seed the bin would hold only the received
     * units and the rest of the on-hand would drop into "unassigned".
     *
     * Must run inside the caller's product-locked transaction.
     *
     * @api
     */
    public function receive(Product|ProductVariant $product, int $quantity, ?int $locationId = null): void
    {
        $this->receiveCounted($product, $quantity, $locationId);
    }

    /**
     * receive(), returning the quantity booked: 0 when there was no location
     * to receive into or nothing to book.
     */
    public function receiveCounted(Product|ProductVariant $product, int $quantity, ?int $locationId = null): int
    {
        if ($quantity <= 0) {
            return 0;
        }

        $locationId ??= $this->primaryLocation($product);

        if ($locationId === null) {
            return 0;
        }

        $this->assertLocation($product, $locationId);
        $onHand = (int) $product->newQueryWithoutScopes()->whereKey($product->id)->value('stock');
        $this->ensureBinned($product, max(0, $onHand - $quantity));

        $this->bins($product)->firstOrCreate(
            [$this->targetColumn($product) => $product->id, 'location_id' => $locationId],
            ['organization_id' => $product->organization_id, 'quantity' => 0],
        )->increment('quantity', $quantity);

        return $quantity;
    }

    /**
     * Apply a signed delta to a product's quantity at one location bin,
     * keeping the per-location breakdown in step with a stock adjustment on
     * the same product. Lazily bins the product first, so the delta lands on
     * top of its real on-hand rather than an empty bin.
     *
     * Must run inside the adjustment's transaction (which holds the product
     * row lock). When $allowNegativeBin is false, refuses to drive the bin
     * below zero. When $respectHolds is true, also refuses to take the bin
     * below the units reserved in it; otherwise (a physical correction) a
     * bin left with fewer units than are reserved there fires
     * reservation_shortfall.
     *
     * @throws InsufficientStockException when the bin would go negative, or below its holds
     *
     * @api
     */
    public function applyDelta(Product|ProductVariant $product, int $locationId, int $delta, bool $allowNegativeBin = false, bool $respectHolds = true): int
    {
        $this->assertLocation($product, $locationId);
        $this->ensureBinned($product);

        $row = $this->bins($product)->firstOrCreate(
            [$this->targetColumn($product) => $product->id, 'location_id' => $locationId],
            ['organization_id' => $product->organization_id, 'quantity' => 0],
        );

        $after = (int) $row->quantity + $delta;

        if (! $allowNegativeBin && $after < 0) {
            throw new InsufficientStockException(
                'Cannot remove '.abs($delta)." units from that location for item {$product->id}: only {$row->quantity} on hand there."
            );
        }

        if ($delta < 0) {
            $held = $this->reservations()->reservedAtLocation($this->productId($product), $locationId, $this->variantId($product));

            if ($respectHolds && $held > 0 && $after < $held) {
                throw new InsufficientStockException(
                    'Cannot remove '.abs($delta)." units from that location for {$product->name}: only "
                    .max(0, (int) $row->quantity - $held)." available there ({$row->quantity} on hand, {$held} reserved)."
                );
            }
        }

        $row->update(['quantity' => $after]);

        if ($delta < 0 && ! $respectHolds) {
            $this->reservations()->reportShortfall($product instanceof ProductVariant ? $product->product : $product, $product instanceof ProductVariant ? $product : null, $locationId, $after);
        }

        return $after;
    }

    /**
     * Seed a product's full current stock at its assigned location if it has
     * no per-location rows yet. No-op once the product is binned, or if it has
     * no assigned location to seed from.
     *
     * $seedQuantity overrides the seeded amount for callers that have already
     * moved products.stock (receive(), opening stock); by default the
     * product's current stock is seeded.
     */
    public function ensureBinned(Product|ProductVariant $product, ?int $seedQuantity = null): void
    {
        if ($this->primaryLocation($product) === null) {
            return;
        }

        $alreadyBinned = $this->bins($product)
            ->exists();

        if ($alreadyBinned) {
            return;
        }

        // firstOrCreate (not create) so that if two callers race past the
        // exists() check the insert is idempotent on the (product, location)
        // unique key rather than throwing a duplicate-key error. Callers hold
        // the product row lock, which already serializes this per product; this
        // is defence in depth.
        $this->bins($product)->firstOrCreate(
            [$this->targetColumn($product) => $product->id, 'location_id' => $this->primaryLocation($product)],
            ['organization_id' => $product->organization_id, 'quantity' => $seedQuantity ?? (int) $product->stock],
        );
    }

    /**
     * Seed a per-location row for every product that has an assigned location
     * but no location rows AT ALL yet, using the product's current stock.
     * Idempotent: any product that already has a bin (at its current location
     * or anywhere else, e.g. after a transfer or a location change) is left
     * untouched, so this is safe to re-run to repair drift after the initial
     * migration backfill.
     *
     * The product-wide existence check matches ensureBinned(): keying on the
     * product's *current* location_id would seed a second full-stock row after
     * a product is reassigned to a new location, doubling SUM(bins).
     *
     * @return int the number of rows created
     */
    public function backfill(?int $organizationId = null): int
    {
        $created = 0;

        Product::query()
            ->whereNotNull('location_id')
            ->when($organizationId !== null, fn ($q) => $q->where('organization_id', $organizationId))
            ->orderBy('id')
            ->chunkById(500, function (Collection $products) use (&$created): void {
                foreach ($products as $product) {
                    $alreadyBinned = ProductLocationStock::query()
                        ->where('product_id', $product->id)
                        ->exists();

                    if ($alreadyBinned) {
                        continue;
                    }

                    ProductLocationStock::create([
                        'organization_id' => $product->organization_id,
                        'product_id' => $product->id,
                        'location_id' => $product->location_id,
                        'quantity' => (int) $product->stock,
                    ]);

                    $created++;
                }
            });

        return $created;
    }

    private function productId(Product|ProductVariant $product): int
    {
        return (int) ($product instanceof ProductVariant ? $product->product_id : $product->id);
    }

    private function variantId(Product|ProductVariant $product): ?int
    {
        return $product instanceof ProductVariant ? (int) $product->id : null;
    }

    private function assertLocation(Product|ProductVariant $product, int $locationId): void
    {
        ProductLocation::query()->where('organization_id', $product->organization_id)->findOrFail($locationId);
    }

    private function bins(Product|ProductVariant $product): Builder
    {
        $model = $product instanceof ProductVariant ? VariantLocationStock::class : ProductLocationStock::class;

        return $model::query()
            ->where('organization_id', $product->organization_id)
            ->where($this->targetColumn($product), $product->id);
    }

    private function targetColumn(Product|ProductVariant $product): string
    {
        return $product instanceof ProductVariant ? 'product_variant_id' : 'product_id';
    }

    private function primaryLocation(Product|ProductVariant $product): ?int
    {
        $id = $product instanceof ProductVariant ? $product->product?->location_id : $product->location_id;

        return $id === null ? null : (int) $id;
    }

}
