<?php

declare(strict_types=1);

namespace App\Domains\Purchasing\Models;

use App\Domains\Catalog\Models\Product;
use App\Domains\Organizations\Models\Concerns\BelongsToOrganization;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Platform\Concerns\LogsActivity;
use App\Domains\Purchasing\Models\PurchaseOrder;
use App\Support\Search;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * Represents a supplier in the system.
 *
 * @property int $id
 * @property int $organization_id
 * @property string $name
 * @property string|null $code
 * @property string|null $contact_name
 * @property string|null $email
 * @property string|null $phone
 * @property string|null $address
 * @property string|null $city
 * @property string|null $state
 * @property string|null $zip_code
 * @property string|null $country
 * @property string|null $website
 * @property string|null $payment_terms
 * @property string|null $currency
 * @property string|null $notes
 * @property array|null $metadata
 * @property bool $is_active
 * @property int|null $rating
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property Carbon|null $deleted_at
 * @property-read string $full_address
 * @property-read Organization $organization
 * @property-read Collection|Product[] $products
 */
class Supplier extends Model
{
    use BelongsToOrganization, HasFactory, LogsActivity, SoftDeletes;

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'organization_id',
        'name',
        'code',
        'contact_name',
        'email',
        'phone',
        'address',
        'city',
        'state',
        'zip_code',
        'country',
        'website',
        'payment_terms',
        'currency',
        'notes',
        'metadata',
        'is_active',
        'rating',
    ];

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'metadata' => 'array',
            'rating' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        // A supplier without a currency bills in its organization's currency,
        // on every surface (web, API, GraphQL, MCP, imports) and on updates
        // that clear it, while an explicitly selected currency is kept.
        // "creating" rather than "saving": the organization is filled in by
        // a creating hook, and saving hooks run before it.
        $defaultCurrency = function (Supplier $record): void {
            $record->currency = filled($record->currency)
                ? strtoupper(trim((string) $record->currency))
                : Organization::currencyFor($record->organization_id === null ? null : (int) $record->organization_id);
        };

        static::creating($defaultCurrency);
        static::updating($defaultCurrency);
    }

    /**
     * Get the organization that owns the supplier.
     *
     * @return BelongsTo<Organization, $this>
     */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    /**
     * Get the products supplied by this supplier.
     *
     * @return BelongsToMany<Product, $this>
     */
    public function products(): BelongsToMany
    {
        return $this->belongsToMany(Product::class, 'product_supplier')
            ->using(ProductSupplier::class)
            ->withPivot(['id', 'cost_price', 'cost_currency', 'supplier_sku', 'lead_time_days', 'minimum_order_quantity', 'is_primary'])
            ->withTimestamps();
    }

    /**
     * Get the purchase orders placed with this supplier.
     *
     * @return HasMany<PurchaseOrder, $this>
     */
    public function purchaseOrders(): HasMany
    {
        return $this->hasMany(PurchaseOrder::class);
    }

    /**
     * Whether the supplier still has open (non-terminal) purchase orders, which
     * must block deletion so their vendor linkage isn't orphaned.
     */
    public function hasOpenPurchaseOrders(): bool
    {
        return $this->purchaseOrders()
            ->whereIn('status', [
                PurchaseOrder::STATUS_DRAFT,
                PurchaseOrder::STATUS_SENT,
                PurchaseOrder::STATUS_PARTIAL,
            ])
            ->exists();
    }

    /**
     * Scope a query to only include suppliers from a specific organization.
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
     * Scope a query to only include active suppliers.
     *
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }

    /**
     * Scope a query to search suppliers.
     *
     * @param  Builder<static>  $query
     * @param  string  $term
     * @return Builder<static>
     */
    public function scopeSearch($query, $term)
    {
        return $query->where(function ($q) use ($term) {
            Search::apply($q, ['name', 'code', 'email', 'contact_name'], $term);
        });
    }

    /**
     * Get the full address as a single string.
     */
    public function getFullAddressAttribute(): string
    {
        $parts = array_filter([
            $this->address,
            $this->city,
            $this->state,
            $this->zip_code,
            $this->country,
        ]);

        return implode(', ', $parts);
    }
}
