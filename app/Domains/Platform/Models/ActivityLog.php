<?php

declare(strict_types=1);

namespace App\Domains\Platform\Models;

use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\User;
use App\Domains\Organizations\Support\OrganizationContext;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * Represents an activity log entry for tracking changes in the system.
 *
 * @property int $id
 * @property int $organization_id
 * @property int|null $user_id
 * @property string $category
 * @property string|null $subject_type
 * @property int|null $subject_id
 * @property string $action
 * @property string|null $description
 * @property array|null $properties
 * @property string|null $ip_address
 * @property string|null $user_agent
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 * @property-read array $changes
 * @property-read \App\Domains\Organizations\Models\Organization $organization
 * @property-read \App\Domains\Organizations\Models\User|null $user
 * @property-read \Illuminate\Database\Eloquent\Model|null $subject
 */
class ActivityLog extends Model
{
    protected $fillable = [
        'organization_id',
        'user_id',
        'category',
        'subject_type',
        'subject_id',
        'action',
        'description',
        'properties',
        'ip_address',
        'user_agent',
    ];

    public const CATEGORY_AUDIT = 'audit';

    public const CATEGORY_SECURITY = 'security';

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'category' => self::CATEGORY_AUDIT,
    ];

    protected $casts = [
        'properties' => 'array',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
    ];

    /**
     * Get the organization that owns the activity log.
     *
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo<\App\Domains\Organizations\Models\Organization, $this>
     */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    /**
     * Get the user who performed the action.
     *
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo<\App\Domains\Organizations\Models\User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Get the subject model (product, order, etc.).
     *
     * @return \Illuminate\Database\Eloquent\Relations\MorphTo<\Illuminate\Database\Eloquent\Model, $this>
     */
    public function subject(): MorphTo
    {
        return $this->morphTo();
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
     * Scope to filter by subject type.
     *
     * @param \Illuminate\Database\Eloquent\Builder<static> $query
     * @param string $subjectType
     * @param int|null $subjectId
     * @return \Illuminate\Database\Eloquent\Builder<static>
     */
    public function scopeForSubject($query, $subjectType, $subjectId = null)
    {
        $query->where('subject_type', $subjectType);

        if ($subjectId) {
            $query->where('subject_id', $subjectId);
        }

        return $query;
    }

    /**
     * Scope to filter by category (audit or security).
     *
     * @param \Illuminate\Database\Eloquent\Builder<static> $query
     * @param string $category
     * @return \Illuminate\Database\Eloquent\Builder<static>
     */
    public function scopeForCategory($query, $category)
    {
        return $query->where('category', $category);
    }

    /**
     * Scope to filter by action.
     *
     * @param \Illuminate\Database\Eloquent\Builder<static> $query
     * @param string $action
     * @return \Illuminate\Database\Eloquent\Builder<static>
     */
    public function scopeForAction($query, $action)
    {
        return $query->where('action', $action);
    }

    /**
     * Get formatted changes for display.
     *
     * @return array<string, array{old: mixed, new: mixed}>
     */
    public function getChangesAttribute(): array
    {
        $properties = $this->properties ?? [];

        if (isset($properties['old'], $properties['new'])) {
            $changes = [];
            foreach ($properties['new'] as $key => $newValue) {
                $oldValue = $properties['old'][$key] ?? null;
                if ($oldValue != $newValue) {
                    $changes[$key] = [
                        'old' => $oldValue,
                        'new' => $newValue,
                    ];
                }
            }
            return $changes;
        }

        return $properties;
    }

    /**
     * The organization an entry about $subject belongs in: a user account's
     * home organization (which owns it), else the subject's own organization,
     * else the one the work runs in (the active organization, or the one a
     * core service runs inside with ActiveOrganization::runAs()).
     */
    private static function organizationFor(Model $subject): ?int
    {
        if ($subject instanceof User && $subject->homeOrganizationId() !== null) {
            return $subject->homeOrganizationId();
        }

        $own = $subject->getAttribute('organization_id');

        if ($own !== null && ! $subject instanceof User) {
            return (int) $own;
        }

        return app(OrganizationContext::class)->id();
    }

    /**
     * Log an activity.
     *
     * @param string $action
     * @param \Illuminate\Database\Eloquent\Model $subject
     * @param string|null $description
     * @param array|null $properties
     * @return static|null
     */
    public static function log(
        string $action,
        Model $subject,
        ?string $description = null,
        ?array $properties = null
    ): ?self {
        // Guard against missing auth context
        if (!auth()->check()) {
            return null;
        }

        $user = auth()->user();
        // Only staff accounts are attributed here: user_id references users,
        // and a customer portal contact (customer guard) is not one. Portal
        // actions are logged explicitly by the portal against the contact.
        if (! $user instanceof User || ! $user->organization_id) {
            return null;
        }

        // A user deleting their own account is gone by the time the row is
        // written; naming them would break the user_id foreign key (and, on
        // PostgreSQL, abort the surrounding transaction).
        $actorDeleted = $subject instanceof User && ! $subject->exists && $subject->is($user);

        return self::create([
            'organization_id' => self::organizationFor($subject),
            'user_id' => $actorDeleted ? null : $user->id,
            'subject_type' => $subject->getMorphClass(),
            'subject_id' => $subject->id ?? $subject->getKey(),
            'action' => $action,
            'description' => $description,
            'properties' => $properties,
            'ip_address' => request()->ip(),
            'user_agent' => request()->userAgent(),
        ]);
    }
}
