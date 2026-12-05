<?php

declare(strict_types=1);

namespace App\Domains\Organizations\Models;

use App\Domains\Organizations\Enums\Permission;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Platform\Concerns\HasSlug;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * Represents a role that can be assigned to users.
 *
 * @property int $id
 * @property string $name
 * @property string $slug
 * @property string|null $description
 * @property int|null $organization_id
 * @property array|null $permissions
 * @property bool $is_system
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 * @property-read \App\Domains\Organizations\Models\Organization|null $organization
 * @property-read \Illuminate\Database\Eloquent\Collection|\App\Domains\Organizations\Models\User[] $users
 * @property-read \Illuminate\Database\Eloquent\Collection|\App\Domains\Organizations\Models\PermissionSet[] $permissionSets
 */
class Role extends Model
{
    use HasSlug;

    protected $fillable = [
        'name',
        'slug',
        'description',
        'organization_id',
        'permissions',
        'is_system',
    ];

    protected $casts = [
        'permissions' => 'array',
        'is_system' => 'boolean',
    ];

    /**
     * Slugs are unique across all organizations (roles.slug has a global
     * unique index, and system roles are looked up by slug), so a new slug is
     * checked against every role, not only the organization's own. Otherwise
     * a name another organization already uses fails with a database error.
     */
    protected function getSlugScopeColumn(): ?string
    {
        return null;
    }

    /**
     * Get the organization that owns the role.
     *
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo<\App\Domains\Organizations\Models\Organization, $this>
     */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    /**
     * Get the users that have this role.
     *
     * @return \Illuminate\Database\Eloquent\Relations\BelongsToMany<\App\Domains\Organizations\Models\User, $this>
     */
    public function users(): BelongsToMany
    {
        // Each assignment names its organization (see RoleAssignment).
        return $this->belongsToMany(User::class, 'role_user')->using(RoleAssignment::class)->withPivot('organization_id');
    }

    /**
     * Get the permission sets assigned to this role.
     *
     * @return \Illuminate\Database\Eloquent\Relations\BelongsToMany<\App\Domains\Organizations\Models\PermissionSet, $this>
     */
    public function permissionSets(): BelongsToMany
    {
        return $this->belongsToMany(PermissionSet::class, 'role_permission_set')
            ->withTimestamps();
    }

    /**
     * Get all permissions including those from permission sets.
     *
     * @return array<string>
     */
    public function getAllPermissions(): array
    {
        $directPermissions = $this->permissions ?? [];

        $setPermissions = $this->permissionSets()
            ->where('is_active', true)
            ->get()
            ->flatMap(fn($set) => $set->permissions)
            ->toArray();

        return array_values(array_unique(array_merge($directPermissions, $setPermissions)));
    }

    /**
     * Apply a permission set to this role.
     *
     * @param \App\Domains\Organizations\Models\PermissionSet $set
     * @return void
     */
    public function applyPermissionSet(PermissionSet $set): void
    {
        $this->permissionSets()->syncWithoutDetaching([$set->id]);
    }

    /**
     * Remove a permission set from this role.
     *
     * @param \App\Domains\Organizations\Models\PermissionSet $set
     * @return void
     */
    public function removePermissionSet(PermissionSet $set): void
    {
        $this->permissionSets()->detach($set->id);
    }

    /**
     * Check if the role has a specific permission.
     *
     * @param \App\Domains\Organizations\Enums\Permission|string $permission
     * @return bool
     */
    public function hasPermission(Permission|string $permission): bool
    {
        $permissionValue = $permission instanceof Permission ? $permission->value : $permission;

        // Check direct permissions first
        if (in_array($permissionValue, $this->permissions ?? [])) {
            return true;
        }

        // Check permission sets
        return $this->permissionSets()
            ->where('is_active', true)
            ->get()
            ->contains(fn($set) => $set->hasPermission($permissionValue));
    }

    /**
     * Check if the role has any of the given permissions.
     *
     * @param array<\App\Domains\Organizations\Enums\Permission|string> $permissions
     * @return bool
     */
    public function hasAnyPermission(array $permissions): bool
    {
        foreach ($permissions as $permission) {
            if ($this->hasPermission($permission)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Check if the role has all of the given permissions.
     *
     * @param array<\App\Domains\Organizations\Enums\Permission|string> $permissions
     * @return bool
     */
    public function hasAllPermissions(array $permissions): bool
    {
        foreach ($permissions as $permission) {
            if (!$this->hasPermission($permission)) {
                return false;
            }
        }
        return true;
    }

    /**
     * Grant a permission to the role.
     *
     * @param \App\Domains\Organizations\Enums\Permission|string $permission
     * @return void
     */
    public function grantPermission(Permission|string $permission): void
    {
        $permissionValue = $permission instanceof Permission ? $permission->value : $permission;
        $permissions = $this->permissions ?? [];

        if (!in_array($permissionValue, $permissions)) {
            $permissions[] = $permissionValue;
            $this->permissions = $permissions;
            $this->save();
        }
    }

    /**
     * Revoke a permission from the role.
     *
     * @param \App\Domains\Organizations\Enums\Permission|string $permission
     * @return void
     */
    public function revokePermission(Permission|string $permission): void
    {
        $permissionValue = $permission instanceof Permission ? $permission->value : $permission;
        $permissions = $this->permissions ?? [];

        if (($key = array_search($permissionValue, $permissions)) !== false) {
            unset($permissions[$key]);
            $this->permissions = array_values($permissions);
            $this->save();
        }
    }

    /**
     * Sync permissions for the role.
     *
     * @param array<\App\Domains\Organizations\Enums\Permission|string> $permissions
     * @return void
     */
    public function syncPermissions(array $permissions): void
    {
        $permissionValues = array_map(function ($permission) {
            return $permission instanceof Permission ? $permission->value : $permission;
        }, $permissions);

        $this->permissions = $permissionValues;
        $this->save();
    }

    /**
     * Scope a query to only include roles from a specific organization.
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
     * Scope a query to only include non-system roles.
     *
     * @param \Illuminate\Database\Eloquent\Builder<static> $query
     * @return \Illuminate\Database\Eloquent\Builder<static>
     */
    public function scopeCustom($query)
    {
        return $query->where('is_system', false);
    }

    /**
     * Scope a query to the built-in system roles: flagged is_system and owned
     * by no organization (RoleSeeder creates them; an organization's own role
     * is never flagged and always has an organization). Columns are
     * qualified because role_user also has an organization_id.
     *
     * @param \Illuminate\Database\Eloquent\Builder<static> $query
     * @return \Illuminate\Database\Eloquent\Builder<static>
     */
    public function scopeSystemRole($query)
    {
        return $query->where('roles.is_system', true)->whereNull('roles.organization_id');
    }

    /**
     * The built-in system role with this slug, never an organization's own
     * role that happens to have the same slug.
     */
    public static function systemBySlug(string $slug): ?self
    {
        return static::query()->systemRole()->where('slug', $slug)->first();
    }
}
