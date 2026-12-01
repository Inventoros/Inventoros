<?php

declare(strict_types=1);

namespace App\Domains\Organizations\Services;

use App\Domains\Notifications\Services\NotificationService;
use App\Domains\Organizations\Enums\Permission;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\OrganizationMembership;
use App\Domains\Organizations\Models\Role;
use App\Domains\Organizations\Models\Scopes\OrganizationScope;
use App\Domains\Organizations\Models\User;
use App\Domains\Organizations\Support\RoleAssignmentGuard;
use App\Domains\Stock\Services\WarehouseAccessService;
use App\Http\Middleware\CheckApiPermission;
use App\Support\Search;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Member management within the acting user's active organization.
 *
 * @api
 */
final class MemberManagementService
{
    public function __construct(
        private readonly OrganizationMembershipService $memberships,
        private readonly ActiveOrganization $active,
        private readonly WarehouseAccessService $warehouses,
    ) {}

    /**
     * Home and added members with their access in the active organization.
     *
     * @api
     */
    public function list(User $actor, ?string $search = null, int $perPage = 25): LengthAwarePaginator
    {
        $actor = $this->manager($actor);
        $orgId = $actor->organization_id;
        $members = $this->memberships->members($orgId)
            ->with([
                'organization:id,name',
                'organizationMemberships' => fn ($q) => $q->where('organization_id', $orgId),
                'warehouses' => fn ($q) => $q->withoutGlobalScope(OrganizationScope::class)->where('warehouses.organization_id', $orgId)
                    ->tap(fn ($q) => $this->warehouses->scopeWarehouses($q, $actor))
                    ->orderBy('name')->select('warehouses.id', 'warehouses.name'),
            ])
            ->when(filled($search), fn ($q) => Search::apply($q, ['name', 'email'], $search))
            ->orderBy('name')->orderBy('id')->paginate($perPage)->withQueryString();

        // User::with('roles') loads each user's home assignments. Read this
        // page's assignments from the active organization's pivots instead.
        $roles = Role::join('role_user', 'roles.id', '=', 'role_user.role_id')
            ->where('role_user.organization_id', $orgId)
            ->where(fn ($q) => $q->where('roles.organization_id', $orgId)->orWhereNull('roles.organization_id'))
            ->whereIn('role_user.user_id', $members->getCollection()->modelKeys())
            ->orderBy('roles.name')->get(['roles.id', 'roles.name', 'roles.slug', 'role_user.user_id'])->groupBy('user_id');

        return $members->through(function (User $user) use ($actor, $orgId, $roles) {
            $home = $user->homeOrganizationId() === $orgId;
            $membership = $user->organizationMemberships->first();
            $member = (clone $user)->useOrganization($orgId, $membership?->role);
            $canEdit = $this->targetViolation($actor, $member) === null;

            return [
                'id' => $user->id, 'name' => $user->name, 'email' => $user->email,
                'kind' => $home ? 'home' : 'added',
                'home_organization' => $user->organization?->only(['id', 'name']),
                'role' => $member->role,
                'roles' => $roles->get($user->id, collect())->map->only(['id', 'name', 'slug'])->values(),
                'warehouses' => $user->warehouses->map->only(['id', 'name']),
                'joined_at' => $home ? $user->created_at : $membership?->created_at,
                'can' => [
                    'edit' => $canEdit,
                    'remove' => $canEdit && ! $home && ($member->role !== 'admin' || ! $this->memberships->isLastAdministrator($actor->organization, $member)),
                ],
            ];
        });
    }

    /**
     * Up to 20 colleagues from organizations where the actor manages members.
     *
     * @api
     */
    public function addable(User $actor, string $search): Collection
    {
        $query = $this->candidates($this->manager($actor));
        if (filled($search)) {
            Search::apply($query, ['name', 'email'], $search);
        }

        return $query->orderBy('name')->orderBy('id')->limit(20)->get(['id', 'name', 'email']);
    }

    private function candidates(User $actor): Builder
    {
        $managed = $this->memberships->organizationsFor($actor)
            ->reject(fn (Organization $org) => $org->id === $actor->organization_id)
            ->filter(fn (Organization $org) => $this->active->userIn($actor, $org->id)?->hasPermission(Permission::MANAGE_MEMBERS))
            ->modelKeys();

        return User::query()
            ->where(fn ($q) => $q->whereIn('users.organization_id', $managed)
                ->orWhereIn('users.id', OrganizationMembership::select('user_id')->whereIn('organization_id', $managed)))
            ->whereNotIn('users.id', $this->memberships->members($actor->organization_id)->select('users.id'));
    }

    /**
     * Add an eligible colleague and grant their initial access atomically.
     *
     * @api
     */
    public function add(User $actor, User $user, string $role, array $roleIds = [], ?array $warehouseIds = null): OrganizationMembership
    {
        return $this->addById($actor, $user->id, $role, $roleIds, $warehouseIds);
    }

    /** Resolve a submitted picker ID against exactly the same pool as the search. */
    public function addById(User $actor, int $userId, string $role, array $roleIds = [], ?array $warehouseIds = null): OrganizationMembership
    {
        return DB::transaction(function () use ($actor, $userId, $role, $roleIds, $warehouseIds) {
            $actor = $this->manager($actor, lock: true);
            $user = $this->candidates($actor)->whereKey($userId)->lockForUpdate()->first();
            if ($user === null) {
                throw ValidationException::withMessages(['user_id' => __('Choose someone you manage who is not already a member here.')]);
            }

            $this->guardRoles($actor, $role, $roleIds);
            if ($this->warehouses->grantsMoreThan($actor, $warehouseIds)) {
                throw ValidationException::withMessages(['warehouse_ids' => __('Choose at least one of your warehouses. Without one, this person could access every warehouse.')]);
            }
            $warehouseIds = $this->warehouseAssignments($actor, null, $warehouseIds);
            $membership = $this->memberships->add($actor->organization, $user, $role, $actor);
            $this->memberships->syncAccess($actor->organization, $user, $roleIds, $warehouseIds, $actor);
            NotificationService::createOrganizationAccessNotification($user, $actor->organization, 'added');

            return $membership;
        });
    }

    /**
     * Replace the member's roles. Null preserves the base role or warehouses.
     *
     * @api
     */
    public function update(User $actor, User $member, ?string $role, array $roleIds, ?array $warehouseIds): void
    {
        DB::transaction(function () use ($actor, $member, $role, $roleIds, $warehouseIds): void {
            $actor = $this->manager($actor, lock: true);
            $member = $this->editableMember($actor, $member);
            $this->guardRoles($actor, $role, $roleIds);
            $warehouseIds = $this->warehouseAssignments($actor, $member, $warehouseIds);
            if ($role !== null) {
                $this->memberships->changeRole($actor->organization, $member, $role, $actor);
            }
            $this->memberships->syncAccess($actor->organization, $member, $roleIds, $warehouseIds, $actor);
        });
    }

    /**
     * Withdraw a guest membership and its local roles, warehouses and tokens.
     *
     * @api
     */
    public function remove(User $actor, User $member): void
    {
        DB::transaction(function () use ($actor, $member): void {
            $actor = $this->manager($actor, lock: true);
            $member = $this->editableMember($actor, $member);
            $this->memberships->remove($actor->organization, $member, $actor);
            NotificationService::createOrganizationAccessNotification($member, $actor->organization, 'withdrawn');
        });
    }

    private function manager(User $actor, bool $lock = false): User
    {
        // Serialize membership and warehouse edits before checking the current
        // grants, including two concurrent attempts to remove administrators.
        $org = Organization::where('is_active', true)->when($lock, fn ($q) => $q->lockForUpdate())->find($actor->organization_id);
        $manager = $org ? $this->active->userIn($actor->id, $org->id) : null;
        $token = $actor->currentAccessToken();
        if ($manager !== null && $token !== null) {
            $manager->withAccessToken($token);
        }
        if (! $manager || $manager->organization_id !== $org->id || ! $manager->hasPermission(Permission::MANAGE_MEMBERS)
            || ! CheckApiPermission::tokenAllows($token)(Permission::MANAGE_MEMBERS->value)) {
            throw ValidationException::withMessages(['organization' => __('You do not have permission to manage members in this organization.')]);
        }

        return $manager->setRelation('organization', $org);
    }

    private function editableMember(User $actor, User $target): User
    {
        $member = $this->memberships->members($actor->organization_id)->lockForUpdate()->findOrFail($target->id);
        $member->useOrganization($actor->organization_id, $this->memberships->roleIn($member, $actor->organization_id));
        if ($reason = $this->targetViolation($actor, $member)) {
            throw ValidationException::withMessages(['member' => __($reason)]);
        }

        return $member;
    }

    private function targetViolation(User $actor, User $member): ?string
    {
        return $actor->is($member)
            ? 'You cannot change your own access here.'
            : RoleAssignmentGuard::targetViolation($member, $actor, changesAccount: false);
    }

    private function guardRoles(User $actor, ?string $role, array $roleIds): void
    {
        if ($reason = RoleAssignmentGuard::violation($roleIds, $actor, $role)) {
            throw ValidationException::withMessages([$roleIds === [] ? 'role' : 'role_ids' => __($reason)]);
        }
    }

    private function warehouseAssignments(User $actor, ?User $member, ?array $warehouseIds): ?array
    {
        if ($warehouseIds === null) {
            return null;
        }
        $allowed = $this->warehouses->accessibleWarehousesQuery($actor)->withoutGlobalScope(OrganizationScope::class)
            ->whereKey($warehouseIds)->pluck('warehouses.id')->all();
        if (! $actor->hasPermission(Permission::MANAGE_WAREHOUSE_USERS)
            || ! CheckApiPermission::tokenAllows($actor->currentAccessToken())(Permission::MANAGE_WAREHOUSE_USERS->value)
            || array_diff($warehouseIds, $allowed) !== []) {
            throw ValidationException::withMessages(['warehouse_ids' => __('You cannot grant this warehouse access.')]);
        }
        if ($member === null) {
            return $allowed;
        }

        $current = $member->warehouses()->withoutGlobalScope(OrganizationScope::class)
            ->where('warehouses.organization_id', $actor->organization_id)->pluck('warehouses.id')->all();
        $accessible = $this->warehouses->accessibleWarehouseIds($actor);
        // The form can replace only the assignments visible to this actor.
        $final = array_merge($allowed, $accessible === null ? [] : array_diff($current, $accessible));
        if ($current !== [] && $final === []) {
            $this->warehouses->guardLastAssignments($actor, [$member], $current, 'warehouse_ids');
        }

        return $final;
    }
}
