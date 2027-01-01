<?php

declare(strict_types=1);

namespace App\Domains\Organizations\Services;

use App\Domains\Organizations\Enums\SecurityEvent;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\OrganizationInvitation;
use App\Domains\Organizations\Models\OrganizationMembership;
use App\Domains\Organizations\Models\PersonalAccessToken;
use App\Domains\Organizations\Models\Role;
use App\Domains\Organizations\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Who belongs to which organization, and with which base role.
 *
 * A user always belongs to their home organization (`users.organization_id`,
 * role `users.role`), which owns the account: its administrators edit and
 * delete it through the ordinary user screens. Further memberships let the
 * same account work in other organizations through the organization
 * switcher or an API token bound to that organization. They are granted and
 * withdrawn here, never by writing organization_user directly, so every
 * change is checked, cleaned up and recorded in both the security log and
 * the `organization_member_*` hooks.
 *
 * The service does not decide WHO may add members: callers (the
 * multi-company plugin, an artisan command) check that the acting user may
 * manage the target organization first.
 *
 * @api
 */
final class OrganizationMembershipService
{
    /** Base roles a membership can carry, as `users.role`. */
    public const ROLES = ['admin', 'manager', 'member'];

    public function __construct(private readonly SecurityEventLogger $security) {}

    /**
     * Whether $user may work in $organizationId: their home organization or
     * another they hold a membership of, either way active and not deleted.
     *
     * @api
     */
    public function isMember(User $user, int $organizationId): bool
    {
        return $this->resolve($user, $organizationId) !== null;
    }

    /**
     * The base role $user holds in $organizationId, or null when they are
     * not a member (or hold no base role there).
     *
     * @api
     */
    public function roleIn(User $user, int $organizationId): ?string
    {
        return $this->resolve($user, $organizationId)['role'] ?? null;
    }

    /**
     * The membership $user would work under in $organizationId, or null.
     *
     * @return array{organization_id: int, role: string|null}|null
     */
    public function resolve(User $user, int $organizationId): ?array
    {
        if ($organizationId === $user->homeOrganizationId()) {
            // A disabled (or deleted) home organization is worked in by nobody.
            return Organization::query()->whereKey($organizationId)->where('is_active', true)->exists()
                ? ['organization_id' => $organizationId, 'role' => $user->homeRole()]
                : null;
        }

        $membership = OrganizationMembership::query()
            ->where('user_id', $user->getKey())
            ->where('organization_id', $organizationId)
            ->whereHas('organization', fn (Builder $q) => $q->where('is_active', true))
            ->first();

        return $membership === null ? null : ['organization_id' => $organizationId, 'role' => $membership->role];
    }

    /**
     * The organizations $user can switch to, home first, then by name.
     *
     * @return Collection<int, Organization>
     *
     * @api
     */
    public function organizationsFor(User $user): Collection
    {
        return $this->organizationsForQuery($user)->get(['id', 'name', 'slug']);
    }

    /** @return Builder<Organization> */
    public function organizationsForQuery(User $user): Builder
    {
        $home = $user->homeOrganizationId();

        return Organization::query()
            ->where('is_active', true)
            ->where(function (Builder $q) use ($user, $home): void {
                $q->whereIn('id', OrganizationMembership::query()->select('organization_id')->where('user_id', $user->getKey()));

                if ($home !== null) {
                    $q->orWhere('id', $home);
                }
            })
            ->when($home !== null, fn (Builder $q) => $q->orderByRaw('CASE WHEN id = ? THEN 0 ELSE 1 END', [$home]))
            ->orderBy('name')->orderBy('id');
    }

    /**
     * Everyone who can work in the organization: its home users and the
     * members added from other organizations.
     *
     * @return Builder<User>
     *
     * @api
     */
    public function members(Organization|int $organization): Builder
    {
        $organizationId = $organization instanceof Organization ? (int) $organization->getKey() : $organization;

        return User::query()->memberOf($organizationId);
    }

    /**
     * Give $user access to $organization with a base role there. Adding an
     * existing member changes their role instead. The home organization's
     * role is users.role, changed through the user screens.
     *
     * @throws ValidationException for an unknown role, the user's home organization, or a deleted or inactive organization
     *
     * @api
     */
    public function add(Organization $organization, User $user, string $role = 'member', ?User $actor = null): OrganizationMembership
    {
        $this->assertRole($role);
        $this->assertNotHome($organization, $user);

        if ($organization->trashed() || ! $organization->is_active) {
            throw ValidationException::withMessages(['organization' => __('Members cannot be added to an inactive organization.')]);
        }

        $existing = OrganizationMembership::query()
            ->where('organization_id', $organization->getKey())
            ->where('user_id', $user->getKey())
            ->first();

        if ($existing !== null) {
            return $this->changeRole($organization, $user, $role, $actor);
        }

        $membership = OrganizationMembership::query()->create([
            'organization_id' => $organization->getKey(),
            'user_id' => $user->getKey(),
            'role' => $role,
        ]);

        $this->revokePendingInvitations((int) $organization->getKey(), $user, $actor);

        $this->security->record(SecurityEvent::MEMBERSHIP_ADDED, $user, $actor, [
            'organization_id' => (int) $organization->getKey(),
            'role' => $role,
        ], organizationId: (int) $organization->getKey());

        $this->alertAdministrators(fn (UserActivityAlertService $alerts, User $member) => $alerts->notifyUserCreated($member, $actor), $organization, $user);
        DB::afterCommit(fn () => do_action('organization_member_added', $membership, $actor));

        return $membership;
    }

    /**
     * Change the base role of a member who joined from another organization.
     *
     * Locks the organization first, then the membership. A caller inside its
     * own transaction must not lock membership or user rows before calling
     * this (call lockAdministrators() first instead), or it can deadlock.
     *
     * @throws ValidationException for an unknown role, the home organization, a non-member, or the organization's last administrator
     *
     * @api
     */
    public function changeRole(Organization $organization, User $user, string $role, ?User $actor = null): OrganizationMembership
    {
        $this->assertRole($role);
        $this->assertNotHome($organization, $user);

        return DB::transaction(function () use ($organization, $user, $role, $actor) {
            $this->lockAdministrators($organization);
            $membership = $this->lockedMembership($organization, $user);
            $previous = $membership->role;

            if ($previous === $role) {
                return $membership;
            }

            if ($previous === 'admin') {
                $this->assertNotLastAdmin($organization, $user);
            }

            $membership->update(['role' => $role]);

            $this->security->record(SecurityEvent::MEMBERSHIP_ROLE_CHANGED, $user, $actor, [
                'organization_id' => (int) $organization->getKey(),
                'from' => $previous,
                'to' => $role,
            ], organizationId: (int) $organization->getKey());

            if ($role === 'admin') {
                $this->alertAdministrators(fn (UserActivityAlertService $alerts, User $member) => $alerts->notifyPromotedToAdmin($member, $actor), $organization, $user);
            }
            DB::afterCommit(fn () => do_action('organization_member_role_changed', $membership, $previous, $actor));

            return $membership;
        });
    }

    /**
     * Replace a member's custom roles and, when supplied, warehouse assignments in this organization.
     * The caller authorizes the grants and withdrawals.
     *
     * @param  int[]  $roleIds
     * @param  int[]|null  $warehouseIds  Null preserves the member's warehouse assignments.
     * @return array{roles: array{attached: int[], detached: int[]}, warehouses: array{attached: int[], detached: int[]}}
     *
     * @api
     */
    public function syncAccess(Organization $organization, User $user, array $roleIds, ?array $warehouseIds, ?User $actor = null): array
    {
        $organizationId = $organization->id;

        return DB::transaction(function () use ($organization, $organizationId, $user, $roleIds, $warehouseIds, $actor) {
            // Serialize with another sync or withdrawal, including for a home membership.
            $this->lockedMembership($organization, $user);
            $member = app(ActiveOrganization::class)->userIn($user->id, $organizationId);
            if ($member === null) {
                throw ValidationException::withMessages(['user' => __('This user is not a member of an active organization with that ID.')]);
            }

            $roles = Role::query()
                ->where(fn (Builder $q) => $q->where('organization_id', $organizationId)->orWhereNull('organization_id'))
                ->whereIn('id', $roleIds)->pluck('id')->all();
            if (array_diff($roleIds, $roles) !== []) {
                throw ValidationException::withMessages(['role_ids' => __('Choose roles available in this organization.')]);
            }

            $unchanged = ['attached' => [], 'detached' => []];
            $changes = [
                'roles' => $this->syncAssignments($member->roles(), $roles),
                'warehouses' => $warehouseIds === null ? $unchanged : $this->syncWarehouses($member, $organizationId, $warehouseIds),
            ];
            if ($changes['roles'] === $unchanged && $changes['warehouses'] === $unchanged) {
                return $changes;
            }

            if ($changes['roles'] !== $unchanged) {
                $names = Role::whereIn('id', array_merge($changes['roles']['attached'], $changes['roles']['detached']))->pluck('name', 'id');
                $this->security->record(SecurityEvent::USER_ROLES_SYNCED, $member, $actor, [
                    'roles_added' => $names->only($changes['roles']['attached'])->values()->all(),
                    'roles_removed' => $names->only($changes['roles']['detached'])->values()->all(),
                ], organizationId: $organizationId);

                if ($member->role !== 'admin'
                    && Role::whereIn('id', $changes['roles']['attached'])->systemRole()->where('slug', 'system-administrator')->exists()) {
                    $this->alertAdministrators(fn (UserActivityAlertService $alerts, User $member) => $alerts->notifyPromotedToAdmin($member, $actor), $organization, $user);
                }
            }

            $this->security->record(SecurityEvent::MEMBERSHIP_ACCESS_CHANGED, $member, $actor, $changes, organizationId: $organizationId);
            DB::afterCommit(fn () => do_action('organization_member_access_changed', $organizationId, $member, $changes, $actor));

            return $changes;
        });
    }

    /**
     * @param  int[]  $warehouseIds
     * @return array{attached: int[], detached: int[]}
     */
    private function syncWarehouses(User $member, int $organizationId, array $warehouseIds): array
    {
        $warehouses = DB::table('warehouses')->where('organization_id', $organizationId);
        $requested = (clone $warehouses)->whereNull('deleted_at')->whereIn('id', $warehouseIds)->pluck('id')->all();
        if (array_diff($warehouseIds, $requested) !== []) {
            throw ValidationException::withMessages(['warehouse_ids' => __('Choose warehouses in this organization.')]);
        }

        // The pivot has no organization_id. Scope the pivots sync may detach as well as the IDs it may attach.
        return $this->syncAssignments($member->warehouses()->wherePivotIn('warehouse_id', $warehouses->select('id')), $requested);
    }

    /**
     * @param  int[]  $ids
     * @return array{attached: int[], detached: int[]}
     */
    private function syncAssignments(BelongsToMany $assignments, array $ids): array
    {
        $changes = $assignments->sync($ids);

        return ['attached' => $changes['attached'], 'detached' => array_values($changes['detached'])];
    }

    /**
     * End the invitations still open for someone who joined another way or was
     * withdrawn, or whose account was created or deleted, so an old one cannot
     * let them in later.
     */
    public function revokePendingInvitations(int $organizationId, User $user, ?User $actor): void
    {
        $pending = OrganizationInvitation::pending()->where('organization_id', $organizationId)
            ->where('email', Str::lower((string) $user->email))->lockForUpdate()->get();

        foreach ($pending as $invitation) {
            $invitation->update(['revoked_at' => now()]);
            $this->security->record(SecurityEvent::INVITATION_REVOKED, $invitation, $actor, organizationId: $organizationId);
            DB::afterCommit(fn () => do_action('organization_invitation_revoked', $invitation, $actor));
        }
    }

    /**
     * Withdraw a membership. Everything the user held in that organization
     * goes with it: their roles and warehouse assignments there, and the API
     * tokens bound to it. Their account, home organization and other
     * memberships are untouched; their next request in that organization
     * falls back to their home organization.
     *
     * Locks the organization first, then the membership. A caller inside its
     * own transaction must not lock membership or user rows before calling
     * this (call lockAdministrators() first instead), or it can deadlock.
     *
     * @throws ValidationException for the home organization, a non-member, or the organization's last administrator
     *
     * @api
     */
    public function remove(Organization $organization, User $user, ?User $actor = null): void
    {
        $this->assertNotHome($organization, $user);
        $organizationId = (int) $organization->getKey();

        DB::transaction(function () use ($organization, $user, $actor, $organizationId): void {
            $this->lockAdministrators($organization);
            $membership = $this->lockedMembership($organization, $user);

            if ($membership->role === 'admin') {
                $this->assertNotLastAdmin($organization, $user);
            }

            $membership->delete();

            DB::table('role_user')
                ->where('user_id', $user->getKey())
                ->where('organization_id', $organizationId)
                ->delete();
            $user->forgetRoles();

            DB::table('warehouse_user')
                ->where('user_id', $user->getKey())
                ->whereIn('warehouse_id', DB::table('warehouses')->select('id')->where('organization_id', $organizationId))
                ->delete();

            // Minted tokens first, deepest first: a long mint chain must
            // not lean on the foreign key cascade (MySQL stops at 15 levels).
            PersonalAccessToken::revokeWithMinted(PersonalAccessToken::query()
                ->where('tokenable_type', (new User)->getMorphClass())
                ->where('tokenable_id', $user->getKey())
                ->where('organization_id', $organizationId)
                ->pluck('id')
                ->all());

            $this->revokePendingInvitations($organizationId, $user, $actor);

            $this->security->record(SecurityEvent::MEMBERSHIP_REMOVED, $user, $actor, [
                'organization_id' => $organizationId,
                'role' => $membership->role,
            ], organizationId: $organizationId);

            DB::afterCommit(fn () => do_action('organization_member_removed', $organizationId, $user, $actor));
        });
    }

    /**
     * Create an organization with $admin as one of its administrators (a
     * membership: $admin keeps their own home organization).
     *
     * @param  array<string, mixed>  $attributes  Organization attributes (name required)
     * @param  array<string, mixed>  $context  Creation source and caller-supplied plugin context
     *
     * @api
     */
    public function createOrganization(array $attributes, User $admin, ?User $actor = null, array $context = []): Organization
    {
        $actor ??= $admin;
        $context += ['source' => 'service'];

        return DB::transaction(function () use ($attributes, $admin, $actor, $context) {
            $organization = Organization::query()->create(['is_active' => true] + $attributes);

            $this->add($organization, $admin, 'admin', $actor);
            $this->security->record(SecurityEvent::ORGANIZATION_CREATED, $organization, $actor,
                Arr::only($context, ['source', 'created_from_organization_id']), organizationId: $organization->id);

            DB::afterCommit(fn () => do_action('organization_created', $organization, $actor, $context));

            return $organization;
        });
    }

    /**
     * Every organization the user holds a membership row for (home
     * included), with the base role there, whether or not the organization
     * is active; deleted organizations are left out. For checks that must
     * consider access the user could regain, not only what they can use now.
     *
     * @return array<int, string|null>
     */
    public function allMemberships(User $user): array
    {
        return OrganizationMembership::query()
            ->where('user_id', $user->getKey())
            ->whereHas('organization')
            ->pluck('role', 'organization_id')
            ->mapWithKeys(fn ($role, $organizationId) => [(int) $organizationId => $role])
            ->all();
    }

    /**
     * Lock the organizations whose administrators are about to change, in id
     * order. Two changes that could each remove an administrator then run
     * one after the other, and the second sees the first, so both cannot
     * pass the last-administrator check. Call it inside the transaction that
     * runs isLastAdministrator() and writes the change, before both.
     */
    public function lockAdministrators(Organization|int ...$organizations): void
    {
        if (DB::transactionLevel() === 0) {
            throw new \LogicException('Lock administrators inside the transaction that changes them.');
        }

        $ids = array_values(array_unique(array_map(
            fn (Organization|int $organization): int => $organization instanceof Organization ? (int) $organization->getKey() : $organization,
            $organizations,
        )));

        if ($ids !== []) {
            Organization::withTrashed()->whereKey($ids)->orderBy('id')->lockForUpdate()->get();
        }
    }

    /**
     * Lock $also and every organization $user administers. The set is read
     * again once locked: an organization where they were made an
     * administrator meanwhile is locked too, before anything is checked.
     */
    public function lockAdministeredBy(User $user, Organization|int ...$also): void
    {
        $locked = [];
        $extra = array_map(fn (Organization|int $organization): int => $organization instanceof Organization ? (int) $organization->getKey() : $organization, $also);

        while (($new = array_values(array_diff(array_unique([...$extra, ...$this->administeredOrganizationIds($user)]), $locked))) !== []) {
            $this->lockAdministrators(...$new);
            $locked = [...$locked, ...$new];
        }
    }

    /**
     * The organizations $user is an administrator of: their home
     * organization when their home role is admin, and every organization
     * where they were added as an administrator.
     *
     * @return list<int>
     */
    public function administeredOrganizationIds(User $user): array
    {
        $ids = array_keys(array_filter($this->allMemberships($user), fn ($role): bool => $role === 'admin'));

        if ($user->homeRole() === 'admin' && $user->homeOrganizationId() !== null) {
            $ids[] = (int) $user->homeOrganizationId();
        }

        return array_values(array_unique($ids));
    }

    /**
     * Whether $user is the only administrator of the organization.
     */
    public function isLastAdministrator(Organization|int $organization, User $user): bool
    {
        $organization = $organization instanceof Organization ? $organization : Organization::withTrashed()->findOrFail($organization);

        try {
            $this->assertNotLastAdmin($organization, $user);

            return false;
        } catch (ValidationException) {
            return true;
        }
    }

    /**
     * Send an account activity alert about $user as a member of $organization,
     * once the change is committed.
     *
     * @param  \Closure(UserActivityAlertService, User): void  $alert
     */
    private function alertAdministrators(\Closure $alert, Organization $organization, User $user): void
    {
        DB::afterCommit(function () use ($alert, $organization, $user): void {
            $member = app(ActiveOrganization::class)->userIn((int) $user->getKey(), (int) $organization->getKey());

            if ($member !== null) {
                $alert(app(UserActivityAlertService::class), $member);
            }
        });
    }

    private function lockedMembership(Organization $organization, User $user): OrganizationMembership
    {
        $membership = OrganizationMembership::query()
            ->where('organization_id', $organization->getKey())
            ->where('user_id', $user->getKey())
            ->lockForUpdate()
            ->first();

        if ($membership === null) {
            throw ValidationException::withMessages(['user' => __('This user is not a member of the organization.')]);
        }

        return $membership;
    }

    private function assertRole(string $role): void
    {
        if (! in_array($role, self::ROLES, true)) {
            throw ValidationException::withMessages(['role' => __('The role must be admin, manager or member.')]);
        }
    }

    private function assertNotHome(Organization $organization, User $user): void
    {
        if ((int) $organization->getKey() === $user->homeOrganizationId()) {
            throw ValidationException::withMessages([
                'organization' => __('This is the user\'s home organization; change their role or account through the user screens.'),
            ]);
        }
    }

    private function assertNotLastAdmin(Organization $organization, User $user): void
    {
        $otherAdmins = $this->members($organization)
            ->whereKeyNot($user->getKey())
            ->where(function (Builder $q) use ($organization): void {
                $q->where(fn (Builder $home) => $home->where('users.organization_id', $organization->getKey())->where('users.role', 'admin'))
                    ->orWhereIn('users.id', OrganizationMembership::query()->select('user_id')
                        ->where('organization_id', $organization->getKey())
                        ->where('role', 'admin'));
            })
            ->exists();

        if (! $otherAdmins) {
            throw ValidationException::withMessages(['role' => __('Cannot remove the last administrator of the organization.')]);
        }
    }
}
