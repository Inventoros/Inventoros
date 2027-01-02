<?php

declare(strict_types=1);

namespace App\Domains\Scanning\Models;

use App\Domains\Organizations\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * One operator working one workflow, optionally against one core document.
 *
 * @property int $id
 * @property int $organization_id
 * @property int|null $user_id
 * @property string $workflow
 * @property string $status
 * @property string|null $open_key
 * @property string|null $reference_type
 * @property int|null $reference_id
 * @property string|null $reference_label
 * @property int|null $shipment_id
 * @property array<string, mixed>|null $summary
 * @property Carbon|null $completed_at
 * @property Carbon $created_at
 */
final class ScanSession extends Model
{
    public const OPEN = 'open';

    public const COMPLETED = 'completed';

    public const CANCELLED = 'cancelled';

    protected $table = 'scan_sessions';

    protected $fillable = [
        'organization_id', 'user_id', 'workflow', 'status', 'reference_type', 'reference_id',
        'reference_label', 'shipment_id', 'summary', 'completed_at',
    ];

    protected static function booted(): void
    {
        // Held only while open (see the 2026_12_31_600001 migration): the
        // unique index then allows one open session per user, workflow and
        // document, and any number of closed ones.
        self::saving(function (self $session): void {
            // A session that was already open without a key is an older
            // duplicate the migration left unkeyed: it keeps no key, so saving
            // it does not collide with the newer one that holds it.
            if ($session->exists && $session->status === self::OPEN
                && $session->getOriginal('status') === self::OPEN && $session->getOriginal('open_key') === null) {
                return;
            }

            $session->open_key = $session->status === self::OPEN && $session->user_id !== null
                ? self::openKey((int) $session->user_id, $session->workflow, $session->reference_type, $session->reference_id)
                : null;
        });
    }

    public static function openKey(int $userId, string $workflow, ?string $referenceType, ?int $referenceId): string
    {
        return implode('|', [$userId, $workflow, $referenceType ?? '', $referenceId ?? '']);
    }

    protected function casts(): array
    {
        return [
            'organization_id' => 'integer',
            'user_id' => 'integer',
            'reference_id' => 'integer',
            'shipment_id' => 'integer',
            'summary' => 'array',
            'completed_at' => 'datetime',
        ];
    }

    /**
     * @return HasMany<ScanSessionLine, $this>
     */
    public function lines(): HasMany
    {
        return $this->hasMany(ScanSessionLine::class, 'scan_session_id')->orderBy('id');
    }

    /**
     * @return HasMany<Scan, $this>
     */
    public function scans(): HasMany
    {
        return $this->hasMany(Scan::class, 'scan_session_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function isOpen(): bool
    {
        return $this->status === self::OPEN;
    }

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeForOrganization(Builder $query, int $organizationId): Builder
    {
        return $query->where('organization_id', $organizationId);
    }
}
