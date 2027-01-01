<?php

declare(strict_types=1);

namespace App\Domains\Stock\Models;

use App\Domains\Catalog\Models\Product;
use App\Domains\Organizations\Models\Concerns\BelongsToOrganization;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Support\OrganizationCalendar;
use App\Models\Scopes\OrganizationScope;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Represents a batch of a product for batch tracking.
 *
 * @property int $id
 * @property int $organization_id
 * @property int $product_id
 * @property string $batch_number
 * @property int $quantity
 * @property Carbon|null $manufactured_date
 * @property Carbon|null $expiry_date
 * @property string|null $notes
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Organization $organization
 * @property-read Product $product
 */
class ProductBatch extends Model
{
    use BelongsToOrganization, HasFactory;

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'organization_id',
        'product_id',
        'batch_number',
        'quantity',
        'manufactured_date',
        'expiry_date',
        'notes',
    ];

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected function casts(): array
    {
        return [
            'quantity' => 'integer',
            'manufactured_date' => 'date',
            'expiry_date' => 'date',
        ];
    }

    /**
     * Get the organization that owns this batch.
     *
     * @return BelongsTo<Organization, $this>
     */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    /**
     * Get the product that owns this batch.
     *
     * @return BelongsTo<Product, $this>
     */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /**
     * Scope a query to only include batches from a specific organization.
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
     * Check if the batch is expired.
     */
    public function isExpired(?CarbonInterface $onDate = null): bool
    {
        return $this->expiry_date !== null
            && $this->expiry_date->toDateString()
                < ($onDate ?? OrganizationCalendar::today($this->organization))->toDateString();
    }

    /**
     * The next generated batch number of the day: BATCH-YYYYMMDD-0001, ...
     *
     * One sequence per organization, across all its products. The numeric
     * maximum wins (-10000 follows -9999). Numbers typed by hand may start
     * with the day's prefix and end in something other than the counter
     * (BATCH-20261229-0003-B, BATCH-20261229-ABCD); they are skipped, since
     * reading their tail as the counter would hand out a number already used
     * for the rest of the day. The read is not atomic: callers insert inside
     * a transaction that SequenceNumberRetry owns, and the unique index on
     * (organization, product, batch_number) turns a collision into a retry.
     */
    public static function generateBatchNumber(int $organizationId): string
    {
        // The organization's day, not the server's.
        $day = OrganizationCalendar::today(Organization::query()->withoutGlobalScopes()->find($organizationId));
        $prefix = 'BATCH-'.$day->format('Ymd').'-';

        // Longest first, then highest, as SequenceNumber orders: the first
        // number whose tail is all digits holds the counter's maximum.
        $numbers = static::query()
            ->withoutGlobalScope(OrganizationScope::class)
            ->where('organization_id', $organizationId)
            ->where('batch_number', 'like', $prefix.'%')
            ->orderByRaw('LENGTH(batch_number) DESC')
            ->orderByDesc('batch_number')
            ->toBase()
            ->lazy(50)
            ->pluck('batch_number');

        $last = 0;

        foreach ($numbers as $number) {
            $tail = substr((string) $number, strlen($prefix));

            if ($tail !== '' && ctype_digit($tail)) {
                $last = (int) $tail;

                break;
            }
        }

        return $prefix.str_pad((string) ($last + 1), 4, '0', STR_PAD_LEFT);
    }
}
