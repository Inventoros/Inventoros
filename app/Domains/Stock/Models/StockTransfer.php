<?php

declare(strict_types=1);

namespace App\Domains\Stock\Models;

use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\User;
use App\Domains\Organizations\Support\OrganizationCalendar;
use App\Domains\Platform\Concerns\LogsActivity;
use App\Domains\Platform\Support\SequenceNumber;
use App\Domains\Stock\Models\Warehouse;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * Represents a stock transfer between two locations.
 *
 * @property int $id
 * @property int $organization_id
 * @property string $transfer_number
 * @property int $from_location_id
 * @property int $to_location_id
 * @property int $transferred_by
 * @property string $status
 * @property string|null $notes
 * @property \Illuminate\Support\Carbon|null $completed_at
 * @property bool $complete_on_approval completed as soon as its approval is granted (scan station moves)
 * @property string|null $approval_kind null for approval before the move; 'review' for a move that posted and is reviewed afterwards
 * @property int|null $reversal_transfer_id the transfer that moved the goods back when its review was rejected
 * @property int|null $undo_transfer_id the transfer that undid this reviewed move at the scan station
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 * @property-read \App\Domains\Organizations\Models\Organization $organization
 * @property-read \App\Domains\Stock\Models\ProductLocation $fromLocation
 * @property-read \App\Domains\Stock\Models\ProductLocation $toLocation
 * @property-read \App\Domains\Organizations\Models\User $transferredBy
 * @property-read \Illuminate\Database\Eloquent\Collection|\App\Domains\Stock\Models\StockTransferItem[] $items
 */
class StockTransfer extends Model
{
    use LogsActivity;

    protected $fillable = [
        'organization_id',
        'from_warehouse_id',
        'to_warehouse_id',
        'transfer_number',
        'from_location_id',
        'to_location_id',
        'transferred_by',
        'status',
        'is_inter_warehouse',
        'shipping_method',
        'tracking_number',
        'shipped_at',
        'prepared_at',
        'stock_dispatched_at',
        'estimated_arrival',
        'notes',
        'completed_at',
        'completed_by',
        'approval_status',
        'approval_requested_by',
        'approval_requested_at',
        'approved_by',
        'approved_at',
        'approval_notes',
    ];

    /**
     * Approval states. NULL means no approval was asked for.
     */
    public const APPROVAL_PENDING = 'pending';

    public const APPROVAL_APPROVED = 'approved';

    public const APPROVAL_REJECTED = 'rejected';

    /**
     * approval_kind of a scan station move that posted at once and waits for
     * review (ApprovalSettings::TRANSFERS_REVIEW_AFTER). Approving it
     * acknowledges it; rejecting it reverses it with a second transfer. Null
     * means an ordinary approval, given before the transfer moves.
     */
    public const KIND_REVIEW = 'review';

    /**
     * Where a transfer was created, as StockTransferService::create() is
     * told by its caller (never by request data). Decides whether it is held
     * for approval: a station move is reviewed afterwards in review-after
     * mode, and a reversal is never held.
     */
    public const ORIGIN_MANUAL = 'manual';

    public const ORIGIN_STATION = 'station';

    public const ORIGIN_REVERSAL = 'reversal';

    public const ORIGINS = [self::ORIGIN_MANUAL, self::ORIGIN_STATION, self::ORIGIN_REVERSAL];

    /**
     * Set by the approval that decided this instance: true when approving it
     * also booked it (a scan station move). Never an attribute, so it is not
     * saved, serialized or passed to hooks, and a transfer read back from the
     * database has it false.
     */
    public bool $bookedByApproval = false;

    protected function casts(): array
    {
        return [
            'is_inter_warehouse' => 'boolean',
            'prepared_at' => 'datetime',
            'stock_dispatched_at' => 'datetime',
            'shipped_at' => 'datetime',
            'estimated_arrival' => 'datetime',
            'completed_at' => 'datetime',
            'approval_requested_at' => 'datetime',
            'approved_at' => 'datetime',
            'complete_on_approval' => 'boolean',
        ];
    }

    /**
     * Get the organization that owns the transfer.
     *
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo<\App\Domains\Organizations\Models\Organization, $this>
     */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function fromWarehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class, 'from_warehouse_id');
    }

    public function toWarehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class, 'to_warehouse_id');
    }

    /**
     * Get the source location, archived or not: the transfer's history keeps
     * naming it.
     *
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo<\App\Domains\Stock\Models\ProductLocation, $this>
     */
    public function fromLocation(): BelongsTo
    {
        return $this->belongsTo(ProductLocation::class, 'from_location_id')->withTrashed();
    }

    /**
     * Get the destination location.
     *
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo<\App\Domains\Stock\Models\ProductLocation, $this>
     */
    public function toLocation(): BelongsTo
    {
        return $this->belongsTo(ProductLocation::class, 'to_location_id')->withTrashed();
    }

    /**
     * Get the user who initiated the transfer.
     *
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo<\App\Domains\Organizations\Models\User, $this>
     */
    public function transferredBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'transferred_by');
    }

    /**
     * Get the user who completed the transfer (null before completion and on
     * transfers completed before this was recorded). Named completer, not
     * completedBy, so it does not serialize over the completed_by column.
     *
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo<\App\Domains\Organizations\Models\User, $this>
     */
    public function completer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'completed_by');
    }

    /**
     * Get the user who approved or rejected this transfer.
     *
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo<\App\Domains\Organizations\Models\User, $this>
     */
    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    /**
     * The transfer that reversed this one when its review was rejected.
     *
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo<\App\Domains\Stock\Models\StockTransfer, $this>
     */
    public function reversalTransfer(): BelongsTo
    {
        return $this->belongsTo(self::class, 'reversal_transfer_id');
    }

    /**
     * On a reversal: the rejected review it moved back.
     *
     * @return \Illuminate\Database\Eloquent\Relations\HasOne<\App\Domains\Stock\Models\StockTransfer, $this>
     */
    public function reversedTransfer(): HasOne
    {
        return $this->hasOne(self::class, 'reversal_transfer_id');
    }

    /**
     * The transfer that undid this reviewed move at the scan station. While
     * it stands, rejecting the review must not move the goods back again.
     *
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo<\App\Domains\Stock\Models\StockTransfer, $this>
     */
    public function undoTransfer(): BelongsTo
    {
        return $this->belongsTo(self::class, 'undo_transfer_id');
    }

    /**
     * Whether this is a move that posted at once and is reviewed afterwards.
     */
    public function isReview(): bool
    {
        return $this->approval_kind === self::KIND_REVIEW;
    }

    /**
     * Whether shipping or completing this transfer still waits on approval.
     * A review never does: its goods have already moved.
     */
    public function awaitsApproval(): bool
    {
        return ! $this->isReview()
            && in_array($this->approval_status, [self::APPROVAL_PENDING, self::APPROVAL_REJECTED], true);
    }

    /**
     * Get the items in this transfer.
     *
     * @return \Illuminate\Database\Eloquent\Relations\HasMany<\App\Domains\Stock\Models\StockTransferItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(StockTransferItem::class);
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
     * Generate a unique transfer number scoped by organization.
     *
     * @param int|null $organizationId
     * @return string
     */
    public static function generateTransferNumber(?int $organizationId = null): string
    {
        // The organization's day, not the server's.
        $day = OrganizationCalendar::today($organizationId === null ? null : Organization::query()->withoutGlobalScopes()->find($organizationId));

        return SequenceNumber::next(static::class, 'transfer_number', 'ST-'.$day->format('Ymd').'-', $organizationId);
    }
}
