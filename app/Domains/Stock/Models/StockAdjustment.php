<?php

declare(strict_types=1);

namespace App\Domains\Stock\Models;

use App\Domains\Catalog\Models\Product;
use App\Domains\Catalog\Models\ProductVariant;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\User;
use App\Domains\Platform\Exceptions\InvalidStateException;
use App\Domains\Stock\Exceptions\InsufficientStockException;
use App\Domains\Stock\Services\ProductLocationStockService;
use App\Domains\Stock\Services\StockReservationService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Represents a stock adjustment record for a product or variant.
 *
 * @property int $id
 * @property int $organization_id
 * @property int $product_id
 * @property int|null $product_variant_id
 * @property int|null $user_id
 * @property string $type
 * @property int $quantity_before
 * @property int $quantity_after
 * @property int $adjustment_quantity
 * @property string|null $reason
 * @property string|null $notes
 * @property string|null $reference_type
 * @property int|null $reference_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Organization $organization
 * @property-read Product $product
 * @property-read User|null $user
 * @property-read ProductVariant|null $variant
 * @property-read Model|null $reference
 */
class StockAdjustment extends Model
{
    protected $fillable = [
        'organization_id',
        'product_id',
        'product_variant_id',
        'location_id',
        'user_id',
        'type',
        'quantity_before',
        'quantity_after',
        'adjustment_quantity',
        'reason',
        'notes',
        'reference_type',
        'reference_id',
    ];

    protected $casts = [
        'quantity_before' => 'integer',
        'quantity_after' => 'integer',
        'adjustment_quantity' => 'integer',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
    ];

    /**
     * Get the organization that owns the stock adjustment.
     *
     * @return BelongsTo<Organization, $this>
     */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    /**
     * The location bin the adjustment landed in, when it named one.
     *
     * @return BelongsTo<ProductLocation, $this>
     */
    public function location(): BelongsTo
    {
        return $this->belongsTo(ProductLocation::class, 'location_id');
    }

    /**
     * Get the product associated with the adjustment.
     *
     * @return BelongsTo<Product, $this>
     */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class)->withTrashed();
    }

    /**
     * Get the user who made the adjustment.
     *
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Get the variant associated with the adjustment.
     *
     * @return BelongsTo<ProductVariant, $this>
     */
    public function variant(): BelongsTo
    {
        return $this->belongsTo(ProductVariant::class, 'product_variant_id')->withTrashed();
    }

    /**
     * Get the reference model (Order, Purchase, etc.).
     *
     * @return MorphTo<Model, $this>
     */
    public function reference(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * Scope to filter by variant.
     *
     * @param  Builder<static>  $query
     * @param  int  $variantId
     * @return Builder<static>
     */
    public function scopeForVariant($query, $variantId)
    {
        return $query->where('product_variant_id', $variantId);
    }

    /**
     * Scope to filter by organization.
     *
     * @param  Builder<static>  $query
     * @param  int  $organizationId
     * @return Builder<static>
     */
    public function scopeForOrganization($query, $organizationId)
    {
        return $query->where('organization_id', $organizationId);
    }

    /**
     * Scope to filter by product.
     *
     * @param  Builder<static>  $query
     * @param  int  $productId
     * @return Builder<static>
     */
    public function scopeForProduct($query, $productId)
    {
        return $query->where('product_id', $productId);
    }

    /**
     * Scope to filter by type.
     *
     * @param  Builder<static>  $query
     * @param  string  $type
     * @return Builder<static>
     */
    public function scopeOfType($query, $type)
    {
        return $query->where('type', $type);
    }

    /**
     * Why a manual adjustment must name a variant.
     */
    public const VARIANT_REQUIRED_MESSAGE = 'This product is sold by variant. Choose a variant to adjust its stock.';

    /**
     * Refuse a manual product-level adjustment on a product that keeps its
     * stock on its variants: products.stock is ignored for it, so the units
     * would be on the ledger but on hand nowhere.
     *
     * Manual adjustment entry points call this (ApprovalService for web,
     * REST, MCP and the scan station; the GraphQL mutation). adjust() itself
     * does not, because internal flows (order restock, returns, transfers,
     * audits, work orders, kits, inter-company moves) route variants
     * themselves and may still book a product line recorded before the
     * product sold by variant.
     *
     * @throws InvalidStateException
     */
    public static function assertProductLevelAdjustable(Product $product): void
    {
        if ($product->stocksOnVariants()) {
            throw new InvalidStateException(__(self::VARIANT_REQUIRED_MESSAGE), 'variant_required');
        }
    }

    /**
     * Create a stock adjustment and update product stock.
     *
     * The per-location bins always move with the total, so SUM(bins) never
     * claims more than products.stock:
     *
     * - with $locationId, the delta lands in that bin;
     * - without one, a decrement drains the bins in fulfilment order
     *   (ProductLocationStockService::consume: warehouse priority, then the
     *   primary location, then the fullest bin) and an increment lands in the
     *   product's primary bin (ProductLocationStockService::receive).
     *
     * Pass $syncBins = false only when the caller books the bins itself
     * around this call (order creation, work orders, the product import).
     *
     * @return static
     *
     * @api
     */
    public static function adjust(
        Product $product,
        int $quantity,
        string $type,
        ?string $reason = null,
        ?string $notes = null,
        ?Model $reference = null,
        bool $allowNegative = true,
        ?User $actor = null,
        ?int $locationId = null,
        bool $syncBins = true,
    ): self {
        return DB::transaction(function () use ($product, $quantity, $type, $reason, $notes, $reference, $allowNegative, $actor, $locationId, $syncBins) {
            // Re-fetch the product with a row lock so concurrent adjustments
            // serialize on this row; otherwise two callers can both read
            // the same pre-image, compute different "after" values, and
            // one update overwrites the other (lost write). A soft-deleted
            // product can still take stock back (cancelling an older order).
            $locked = Product::withTrashed()->where('id', $product->id)->lockForUpdate()->firstOrFail();

            $quantityBefore = $locked->stock;
            $quantityAfter = $quantityBefore + $quantity;

            if (! $allowNegative && $quantityAfter < 0) {
                throw new InsufficientStockException(
                    'Cannot remove '.abs($quantity)." units; only {$quantityBefore} on hand."
                );
            }

            self::assertWithinColumnRange($quantity, (int) $quantityBefore);

            // Stock reservations: a removal that refuses negative stock also
            // refuses to take promised units, unless it records a physical
            // correction (a recount, a damage or loss write-off), which
            // reflects what is really there.
            $reservations = app(StockReservationService::class);
            $respectHolds = ! $allowNegative && ! $reservations->isPhysicalCorrection($type);

            if ($quantity < 0 && $respectHolds) {
                self::assertWithinAvailable($quantity, (int) $quantityBefore, $reservations->reservedTotal((int) $locked->id, null));
            }

            $adjustment = self::create([
                'organization_id' => $locked->organization_id,
                'product_id' => $locked->id,
                'location_id' => $locationId,
                // Prefer an explicit actor (system/console callers that run
                // outside a request) and fall back to the authenticated user.
                'user_id' => $actor?->id ?? auth()->id(),
                'type' => $type,
                'quantity_before' => $quantityBefore,
                'quantity_after' => $quantityAfter,
                'adjustment_quantity' => $quantity,
                'reason' => $reason,
                'notes' => $notes,
                'reference_type' => $reference?->getMorphClass(),
                'reference_id' => $reference?->id,
            ]);

            // When the adjustment names a location, mirror the delta into that
            // location bin so the per-location breakdown stays in step with the
            // total. Done BEFORE updating the total so that lazily seeding an
            // unbinned product reads its pre-adjustment stock (otherwise the
            // delta would be counted twice). Runs under the same product row
            // lock; a short bin with allowNegative=false throws and rolls the
            // whole adjustment back.
            $bins = app(ProductLocationStockService::class);

            if ($locationId !== null) {
                $bins->applyDelta($locked, $locationId, $quantity, allowNegativeBin: $allowNegative, respectHolds: $respectHolds);
            } elseif ($syncBins && $quantity < 0) {
                // No bin named: draw the units out of the bins the way order
                // fulfilment does, before the total drops (the lazy seed reads
                // the pre-adjustment stock).
                $bins->consume($locked, -$quantity, respectHolds: $respectHolds);
            }

            $locked->update(['stock' => $quantityAfter]);

            if ($quantity < 0) {
                // A correction that left fewer units than are promised.
                $reservations->reportShortfall($locked, null, null, (int) $quantityAfter);
            }

            if ($locationId === null && $syncBins && $quantity > 0) {
                // No bin named: book the units into the primary bin, after the
                // total rose (receive() seeds an unbinned product with its
                // pre-adjustment stock). No primary location: they stay
                // unassigned.
                $bins->receive($locked, $quantity);
            }

            // Sync the caller's in-memory instance so $product->stock reflects
            // the new value without an extra query.
            $product->setRawAttributes(
                array_merge($product->getAttributes(), ['stock' => $quantityAfter])
            );
            $product->syncOriginal();

            // Fan out the webhook lifecycle event only once the surrounding
            // stock transaction commits, so subscribers never see an
            // adjustment that was rolled back and the lock is released sooner.
            DB::afterCommit(fn () => do_action('stock_adjusted', $adjustment, $product));

            return $adjustment;
        });
    }

    /**
     * Stock columns are 32-bit integers: an increase past the range is a
     * stock rule every surface reports, not a database error on MySQL and
     * PostgreSQL. Checked on the locked row, so concurrent increases cannot
     * pass it together.
     *
     * @throws InsufficientStockException
     */
    private static function assertWithinColumnRange(int $quantity, int $before): void
    {
        if ($quantity > 0 && $before + $quantity > 2147483647) {
            throw new InsufficientStockException(
                "Cannot add {$quantity} units: stock would exceed the largest quantity that can be stored (2147483647)."
            );
        }
    }

    /**
     * Refuse a removal that would take units promised by stock reservations.
     *
     * @throws InsufficientStockException
     */
    private static function assertWithinAvailable(int $quantity, int $onHand, int $reserved): void
    {
        if ($reserved > 0 && $onHand + $quantity < $reserved) {
            $available = max(0, $onHand - $reserved);

            throw new InsufficientStockException(
                'Cannot remove '.abs($quantity)." units; only {$available} available ({$onHand} on hand, {$reserved} reserved)."
            );
        }
    }

    /**
     * Create a stock adjustment for a product variant.
     *
     * @return static
     *
     * @api
     */
    public static function adjustVariant(
        ProductVariant $variant,
        int $quantity,
        string $type,
        ?string $reason = null,
        ?string $notes = null,
        ?Model $reference = null,
        bool $allowNegative = true,
        ?User $actor = null,
        ?int $locationId = null,
        bool $syncBins = true,
        ?int $preferWarehouseId = null,
    ): self {
        return DB::transaction(function () use ($variant, $quantity, $type, $reason, $notes, $reference, $allowNegative, $actor, $locationId, $syncBins, $preferWarehouseId) {
            Product::withTrashed()->whereKey($variant->product_id)->lockForUpdate()->firstOrFail();

            // Re-fetch the variant with a row lock — same race protection as
            // adjust() above.
            $locked = ProductVariant::withTrashed()->where('id', $variant->id)->lockForUpdate()->firstOrFail();

            $quantityBefore = $locked->stock;
            $quantityAfter = $quantityBefore + $quantity;

            if (! $allowNegative && $quantityAfter < 0) {
                throw new InsufficientStockException(
                    'Cannot remove '.abs($quantity)." units; only {$quantityBefore} on hand."
                );
            }

            self::assertWithinColumnRange($quantity, (int) $quantityBefore);

            // Same reservation rule as adjust().
            $reservations = app(StockReservationService::class);

            if ($quantity < 0 && ! $allowNegative && ! $reservations->isPhysicalCorrection($type)) {
                self::assertWithinAvailable($quantity, (int) $quantityBefore, $reservations->reservedTotal((int) $locked->product_id, (int) $locked->id));
            }

            $adjustment = self::create([
                'organization_id' => $locked->organization_id,
                'product_id' => $locked->product_id,
                'product_variant_id' => $locked->id,
                'location_id' => $locationId,
                // Same actor rule as adjust(): an explicit actor wins.
                'user_id' => $actor?->id ?? auth()->id(),
                'type' => $type,
                'quantity_before' => $quantityBefore,
                'quantity_after' => $quantityAfter,
                'adjustment_quantity' => $quantity,
                'reason' => $reason,
                'notes' => $notes,
                'reference_type' => $reference?->getMorphClass(),
                'reference_id' => $reference?->id,
            ]);

            $bins = app(ProductLocationStockService::class);
            if ($locationId !== null) {
                $bins->applyDelta($locked, $locationId, $quantity, allowNegativeBin: $allowNegative, respectHolds: ! $allowNegative && ! $reservations->isPhysicalCorrection($type));
            } elseif ($syncBins && $quantity < 0) {
                $bins->consume($locked, -$quantity, $preferWarehouseId, respectHolds: ! $allowNegative && ! $reservations->isPhysicalCorrection($type));
            }

            $locked->update(['stock' => $quantityAfter]);

            if ($locationId === null && $syncBins && $quantity > 0) {
                $bins->receive($locked, $quantity);
            }

            if ($quantity < 0) {
                $product = Product::withoutGlobalScopes()->find($locked->product_id);

                if ($product !== null) {
                    $reservations->reportShortfall($product, $locked, null, (int) $quantityAfter);
                }
            }

            $variant->setRawAttributes(
                array_merge($variant->getAttributes(), ['stock' => $quantityAfter])
            );
            $variant->syncOriginal();

            // Pass null for the product so the subscriber resolves it from the
            // adjustment relation; the webhook fires post-commit either way.
            DB::afterCommit(fn () => do_action('stock_adjusted', $adjustment, null));

            return $adjustment;
        });
    }
}
