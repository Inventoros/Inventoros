<?php

declare(strict_types=1);

namespace App\Domains\Scanning\Models;

use App\Domains\Organizations\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One committed scan and what it did.
 *
 * @property int $id
 * @property int $organization_id
 * @property int|null $scan_session_id
 * @property int|null $user_id
 * @property string|null $client_id
 * @property string $workflow
 * @property string $action
 * @property string $outcome
 * @property string|null $code
 * @property int|null $product_id
 * @property int|null $product_variant_id
 * @property int|null $location_id
 * @property int|null $to_location_id
 * @property int $quantity
 * @property string|null $message
 * @property string|null $effect_type
 * @property int|null $effect_id
 * @property array<string, mixed>|null $undo_data
 * @property int|null $undo_of_id
 * @property \Illuminate\Support\Carbon|null $undone_at
 * @property int|null $undone_by
 * @property \Illuminate\Support\Carbon $created_at
 */
final class Scan extends Model
{
    /** The scan changed inventory or a core document. */
    public const APPLIED = 'applied';

    /** The change waits for an approver (core approval rules). */
    public const HELD = 'held';

    /** Recorded in the session only (picked, verified or tallied units). */
    public const RECORDED = 'recorded';

    /** A lookup: nothing changed. */
    public const LOOKUP = 'lookup';

    /** Refused: nothing changed. */
    public const REFUSED = 'refused';

    protected $table = 'scans';

    protected $fillable = [
        'organization_id', 'scan_session_id', 'user_id', 'client_id', 'workflow', 'action', 'outcome', 'code',
        'product_id', 'product_variant_id', 'location_id', 'to_location_id', 'quantity', 'message',
        'effect_type', 'effect_id', 'undo_data', 'undo_of_id', 'undone_at', 'undone_by',
    ];

    protected function casts(): array
    {
        return [
            'organization_id' => 'integer',
            'scan_session_id' => 'integer',
            'user_id' => 'integer',
            'product_id' => 'integer',
            'product_variant_id' => 'integer',
            'location_id' => 'integer',
            'to_location_id' => 'integer',
            'quantity' => 'integer',
            'effect_id' => 'integer',
            'undo_data' => 'array',
            'undo_of_id' => 'integer',
            'undone_at' => 'datetime',
            'undone_by' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<ScanSession, $this>
     */
    public function session(): BelongsTo
    {
        return $this->belongsTo(ScanSession::class, 'scan_session_id');
    }

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeForOrganization(Builder $query, int $organizationId): Builder
    {
        return $query->where('organization_id', $organizationId);
    }

    /**
     * What the station shows for this scan.
     *
     * @return array<string, mixed>
     */
    public function toStation(): array
    {
        return [
            'id' => $this->id,
            'workflow' => $this->workflow,
            'action' => $this->action,
            'outcome' => $this->outcome,
            'code' => $this->code,
            'quantity' => $this->quantity,
            'message' => $this->message,
            'undone' => $this->undone_at !== null,
            'undoable' => $this->undone_at === null && is_array($this->undo_data) && $this->undo_data !== [],
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
