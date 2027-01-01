<?php

declare(strict_types=1);

namespace App\Domains\Sales\Models;

use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\User;
use App\Domains\Organizations\Support\OrganizationCalendar;
use App\Domains\Platform\Support\SequenceNumber;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Represents a return/exchange order (RMA).
 *
 * @property int $id
 * @property int $organization_id
 * @property int $order_id
 * @property string $return_number
 * @property string $type
 * @property string $status
 * @property string $reason
 * @property string|null $notes Shown to the customer in the portal
 * @property string|null $internal_notes Staff only, never shown to the customer
 * @property string $refund_amount
 * @property int|null $processed_by
 * @property \Illuminate\Support\Carbon|null $completed_at
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 * @property-read \App\Domains\Organizations\Models\Organization $organization
 * @property-read \App\Domains\Sales\Models\Order $order
 * @property-read \App\Domains\Organizations\Models\User|null $processor
 * @property-read \Illuminate\Database\Eloquent\Collection|\App\Domains\Sales\Models\ReturnOrderItem[] $items
 */
class ReturnOrder extends Model
{
    protected $fillable = [
        'organization_id',
        'order_id',
        'return_number',
        'type',
        'status',
        'reason',
        'notes',
        'internal_notes',
        'refund_amount',
        'processed_by',
        'completed_at',
    ];

    protected function casts(): array
    {
        return [
            'refund_amount' => 'decimal:2',
            'completed_at' => 'datetime',
        ];
    }

    /**
     * Get the organization that owns this return order.
     *
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo<\App\Domains\Organizations\Models\Organization, $this>
     */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    /**
     * Get the original order.
     *
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo<\App\Domains\Sales\Models\Order, $this>
     */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /**
     * Get the user who processed this return.
     *
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo<\App\Domains\Organizations\Models\User, $this>
     */
    public function processor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'processed_by');
    }

    /**
     * Get the items for this return order.
     *
     * @return \Illuminate\Database\Eloquent\Relations\HasMany<\App\Domains\Sales\Models\ReturnOrderItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(ReturnOrderItem::class);
    }

    /**
     * Scope to filter by organization.
     *
     * @param \Illuminate\Database\Eloquent\Builder<static> $query
     * @param int $organizationId
     * @return \Illuminate\Database\Eloquent\Builder<static>
     */
    public function scopeForOrganization($query, $organizationId)
    {
        return $query->where('organization_id', $organizationId);
    }

    /**
     * Scope to filter by status.
     *
     * @param \Illuminate\Database\Eloquent\Builder<static> $query
     * @param string $status
     * @return \Illuminate\Database\Eloquent\Builder<static>
     */
    public function scopeByStatus($query, $status)
    {
        return $query->where('status', $status);
    }

    /**
     * Scope to filter by type.
     *
     * @param \Illuminate\Database\Eloquent\Builder<static> $query
     * @param string $type
     * @return \Illuminate\Database\Eloquent\Builder<static>
     */
    public function scopeByType($query, $type)
    {
        return $query->where('type', $type);
    }

    /**
     * Generate a unique return number scoped by organization.
     *
     * @param int|null $organizationId
     * @return string
     */
    public static function generateReturnNumber(?int $organizationId = null): string
    {
        // The organization's day, not the server's.
        $day = OrganizationCalendar::today($organizationId !== null ? Organization::query()->withoutGlobalScopes()->find($organizationId) : null);

        return SequenceNumber::next(static::class, 'return_number', 'RMA-'.$day->format('Ymd').'-', $organizationId);
    }
}
