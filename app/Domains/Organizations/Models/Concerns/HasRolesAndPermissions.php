<?php

declare(strict_types=1);

namespace App\Domains\Organizations\Models\Concerns;

use App\Domains\Organizations\Enums\Permission;
use App\Domains\Organizations\Models\Role;
use App\Domains\Organizations\Models\RoleAssignment;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * Role + permission behaviour for the User model.
 *
 * Extracted verbatim from the User god-object (P2-4): the role relationship,
 * admin/manager checks, and the role/permission query + mutation helpers.
 */
trait HasRolesAndPermissions
{
    /**
     * Get the roles the user holds in their active organization.
     *
     * Role assignments are per organization (role_user.organization_id): a
     * role held in one organization grants nothing in another the user is
     * also a member of. On a loaded user the relation reads, attaches, syncs
     * and detaches within the active organization only. Eager loading
     * (`User::with('roles')`) builds the relation without a user, so it
     * matches each user's stored home organization instead.
     *
     * @return BelongsToMany<Role, $this>
     */
    public function roles(): BelongsToMany
    {
        $relation = $this->belongsToMany(Role::class, 'role_user')->using(RoleAssignment::class)->withPivot('organization_id');

        if ($this->exists) {
            // A user without an organization holds no roles (an assignment
            // always names its organization; attaching one fails).
            return $this->organization_id === null
                ? $relation->wherePivotNull('organization_id')
                : $relation->withPivotValue('organization_id', (int) $this->organization_id);
        }

        return $relation->whereExists(function ($query): void {
            $query->selectRaw('1')
                ->from('users as role_user_owner')
                ->whereColumn('role_user_owner.id', 'role_user.user_id')
                ->whereColumn('role_user_owner.organization_id', 'role_user.organization_id');
        });
    }

    /**
     * Roles held in a guest organization, per organization id, so permission
     * checks never read a relation eager-loaded for the home organization.
     *
     * @var array<int, Collection<int, Role>>
     */
    private array $guestOrganizationRoles = [];

    /**
     * The slugs of the built-in roles held, per active organization id (0
     * for none), read once: isAdmin() runs on most permission checks.
     *
     * @var array<int, array<int, string>>
     */
    private array $heldSystemRoleSlugs = [];

    /**
     * The roles that count for permission checks: those held in the active
     * organization.
     *
     * @return Collection<int, Role>
     */
    protected function rolesInActiveOrganization(): Collection
    {
        if (method_exists($this, 'isInGuestOrganization') && $this->isInGuestOrganization()) {
            return $this->guestOrganizationRoles[(int) $this->organization_id] ??= $this->roles()->get();
        }

        return $this->roles;
    }

    /**
     * Check if user is an admin of their organization.
     */
    public function isAdmin(): bool
    {
        // Check if user has the Administrator system role
        return $this->holdsSystemRole(['system-administrator']) || $this->role === 'admin';
    }

    /**
     * Check if user is a manager of their organization.
     */
    public function isManager(): bool
    {
        // Check if user has Administrator or Manager roles
        return $this->isAdmin() || $this->holdsSystemRole(['manager', 'system-manager']);
    }

    /**
     * Whether the user holds one of the given built-in roles. Role names are
     * free text in each organization, so a custom role whose slug happens to
     * match (an organization's own "Manager" role) never counts.
     *
     * @param  array<string>  $roleSlugs
     */
    public function holdsSystemRole(array $roleSlugs): bool
    {
        $organizationId = (int) ($this->organization_id ?? 0);
        $held = $this->heldSystemRoleSlugs[$organizationId] ??= $this->readSystemRoleSlugs();

        return array_intersect($roleSlugs, $held) !== [];
    }

    /**
     * The slugs of the built-in roles held in the active organization: from
     * the roles already loaded for it when there are any, else one query.
     *
     * @return array<int, string>
     */
    private function readSystemRoleSlugs(): array
    {
        $isGuest = method_exists($this, 'isInGuestOrganization') && $this->isInGuestOrganization();
        $loaded = $isGuest
            ? ($this->guestOrganizationRoles[(int) $this->organization_id] ?? null)
            : ($this->relationLoaded('roles') ? $this->getRelation('roles') : null);

        if ($loaded !== null) {
            // The same test as Role::scopeSystemRole().
            return $loaded
                ->filter(fn (Role $role) => (bool) $role->is_system && $role->organization_id === null)
                ->pluck('slug')
                ->values()
                ->all();
        }

        return $this->roles()->systemRole()->pluck('roles.slug')->all();
    }

    /**
     * Forget the roles read for this instance, so the next check reads them
     * again. Done after its roles change through the methods below and when
     * its active organization changes; call it after writing role_user any
     * other way (roles()->sync(), for example).
     */
    public function forgetRoles(): void
    {
        $this->unsetRelation('roles');
        $this->guestOrganizationRoles = [];
        $this->heldSystemRoleSlugs = [];
    }

    /**
     * Check if the user has a specific role.
     */
    public function hasRole(string $roleSlug): bool
    {
        return $this->roles()->where('slug', $roleSlug)->exists();
    }

    /**
     * Check if the user has any of the given roles.
     *
     * @param  array<string>  $roleSlugs
     */
    public function hasAnyRole(array $roleSlugs): bool
    {
        return $this->roles()->whereIn('slug', $roleSlugs)->exists();
    }

    /**
     * Check if the user has all of the given roles.
     *
     * @param  array<string>  $roleSlugs
     */
    public function hasAllRoles(array $roleSlugs): bool
    {
        return $this->roles()->whereIn('slug', $roleSlugs)->count() === count($roleSlugs);
    }

    /**
     * Check if the user has a specific permission.
     */
    public function hasPermission(Permission|string $permission): bool
    {
        // Admins have all permissions
        if ($this->isAdmin()) {
            return true;
        }

        $permissionValue = $permission instanceof Permission ? $permission->value : $permission;

        // Check base role (admin, manager, member) permissions
        if ($this->role) {
            // Only the built-in role: an organization's own role with the
            // same slug must not grant its permissions to every user with
            // this base role in every organization.
            $systemRole = Role::systemBySlug('system-'.$this->role);
            if ($systemRole && $systemRole->hasPermission($permissionValue)) {
                return true;
            }
        }

        // Check custom roles for the permission
        return $this->rolesInActiveOrganization()->contains(function ($role) use ($permissionValue) {
            return $role->hasPermission($permissionValue);
        });
    }

    /**
     * Whether a role assigned to the user in the active organization lists
     * $permission itself. The base role (admin, manager, member) does not
     * count. Used to pick the recipients of stock and new order alerts,
     * which have always gone to holders of an assigned role only.
     */
    public function holdsPermissionThroughAssignedRole(Permission|string $permission): bool
    {
        $permissionValue = $permission instanceof Permission ? $permission->value : $permission;

        return $this->rolesInActiveOrganization()
            ->contains(fn ($role) => in_array($permissionValue, $role->permissions ?? [], true));
    }

    /**
     * Check if the user has any of the given permissions.
     *
     * @param  array<Permission|string>  $permissions
     */
    public function hasAnyPermission(array $permissions): bool
    {
        // Admins have all permissions
        if ($this->isAdmin()) {
            return true;
        }

        foreach ($permissions as $permission) {
            if ($this->hasPermission($permission)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Check if the user has all of the given permissions.
     *
     * @param  array<Permission|string>  $permissions
     */
    public function hasAllPermissions(array $permissions): bool
    {
        // Admins have all permissions
        if ($this->isAdmin()) {
            return true;
        }

        foreach ($permissions as $permission) {
            if (! $this->hasPermission($permission)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Get all permissions for the user across all their roles.
     *
     * @return array<string>
     */
    public function getAllPermissions(): array
    {
        // Admins have all permissions
        if ($this->isAdmin()) {
            return Permission::values();
        }

        $permissions = [];

        // Get permissions from base role (admin, manager, member)
        if ($this->role) {
            // Only the built-in role: an organization's own role with the
            // same slug must not grant its permissions to every user with
            // this base role in every organization.
            $systemRole = Role::systemBySlug('system-'.$this->role);
            if ($systemRole) {
                $permissions = array_merge($permissions, $systemRole->getAllPermissions());
            }
        }

        // Get permissions from custom roles, including those granted through
        // their active permission sets, so this list matches hasPermission().
        // RoleAssignmentGuard relies on it to stop a user managing someone
        // who holds more than they do.
        foreach ($this->rolesInActiveOrganization() as $role) {
            $permissions = array_merge($permissions, $role->getAllPermissions());
        }

        return array_values(array_unique($permissions));
    }

    /**
     * Assign a role to the user.
     */
    public function assignRole(Role|string $role): void
    {
        if ($role instanceof Role) {
            $this->roles()->syncWithoutDetaching([$role->id]);
        } else {
            $roleModel = Role::where('slug', $role)->first();
            if ($roleModel) {
                $this->roles()->syncWithoutDetaching([$roleModel->id]);
            }
        }

        $this->forgetRoles();
    }

    /**
     * Remove a role from the user.
     */
    public function removeRole(Role|string $role): void
    {
        if ($role instanceof Role) {
            $this->roles()->detach($role->id);
        } else {
            $roleModel = Role::where('slug', $role)->first();
            if ($roleModel) {
                $this->roles()->detach($roleModel->id);
            }
        }

        $this->forgetRoles();
    }

    /**
     * Sync roles for the user.
     *
     * @param  array<Role|string>  $roles
     */
    public function syncRoles(array $roles): void
    {
        $roleIds = collect($roles)->map(function ($role) {
            return $role instanceof Role ? $role->id : Role::where('slug', $role)->first()?->id;
        })->filter()->values()->toArray();

        $this->roles()->sync($roleIds);
        $this->forgetRoles();
    }
}
