<?php

declare(strict_types=1);

namespace App\Domains\Stock\Models;

use App\Domains\Catalog\Models\Product;
use App\Domains\Organizations\Models\Concerns\BelongsToOrganization;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Platform\Concerns\LogsActivity;
use App\Domains\Stock\Models\Warehouse;
use Database\Factories\ProductLocationFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * Represents a physical location for storing products.
 *
 * @property int $id
 * @property int $organization_id
 * @property string $name
 * @property string|null $code
 * @property string|null $description
 * @property string|null $aisle
 * @property string|null $shelf
 * @property string|null $bin
 * @property bool $is_active
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property Carbon|null $deleted_at
 * @property-read string $full_location
 * @property-read Organization $organization
 * @property-read Collection|Product[] $products
 */
class ProductLocation extends Model
{
    use BelongsToOrganization, HasFactory, LogsActivity, SoftDeletes;

    protected static function newFactory(): ProductLocationFactory
    {
        return ProductLocationFactory::new();
    }

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'organization_id',
        'warehouse_id',
        'name',
        'code',
        'description',
        'aisle',
        'shelf',
        'bin',
        'capacity',
        'is_active',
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
            'capacity' => 'integer',
        ];
    }

    /**
     * Get the organization that owns the location.
     *
     * @return BelongsTo<Organization, $this>
     */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    /**
     * Get the products at this location.
     *
     * @return HasMany<Product, $this>
     */
    public function products(): HasMany
    {
        return $this->hasMany(Product::class, 'location_id');
    }

    /**
     * Scope a query to only include locations from a specific organization.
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
     * Scope a query to only include active locations.
     *
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }

    /**
     * Get the full location identifier.
     */
    public function getFullLocationAttribute(): string
    {
        $parts = array_filter([
            $this->aisle ? "Aisle {$this->aisle}" : null,
            $this->shelf ? "Shelf {$this->shelf}" : null,
            $this->bin ? "Bin {$this->bin}" : null,
        ]);

        return implode(', ', $parts) ?: $this->name;
    }
}
