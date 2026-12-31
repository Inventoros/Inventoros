<?php

declare(strict_types=1);

namespace App\Domains\Organizations\Services;

use App\Domains\Organizations\Enums\SecurityEvent;
use App\Domains\Organizations\Models\PersonalAccessToken;
use App\Domains\Organizations\Models\Role;
use App\Domains\Organizations\Models\User;
use App\Domains\Organizations\Support\RoleAssignmentGuard;
use App\Domains\Stock\Services\WarehouseAccessService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

/**
 * Creates and updates organization users behind the privilege-escalation
 * guards. Shared by the web Admin\UserController and the REST API so a
 * delegated user manager cannot mint an admin through either surface.
 */
final class UserManagementService
{
    /**
     * Create a user in the actor's organization.
     *
     * @param  array{name: string, email: string, password: string, role: string, role_ids?: array<int, int|string>|null}  $data
     */
    public function create(User $actor, array $data): User
    {
        $this->assertCanAssignRoles($data['role_ids'] ?? [], $actor, $data['role']);

        return DB::transaction(function () use ($actor, $data) {
            $newUser = User::create([
                'name' => $data['name'],
                // Stored lowercase like every other way an account gets an
                // address, so its owner can sign in whatever capitals they type.
                'email' => mb_strtolower(trim($data['email'])),
                'password' => Hash::make($data['password']),
                'organization_id' => $actor->organization_id,
                'role' => $data['role'],
            ]);

            app(WarehouseAccessService::class)->limitNewUser($actor, $newUser);

            // Assign additional custom roles if provided
            if (! empty($data['role_ids'])) {
                $this->logRoleSync($newUser, $actor, $newUser->roles()->sync($data['role_ids']));
                $newUser->forgetRoles();
            }

            return $newUser;
        });
    }

    /**
     * Update a user in the actor's organization.
     *
     * @param  array{name: string, email: string, password?: string|null, role: string, role_ids?: array<int, int|string>|null}  $data
     *
     * @throws ValidationException when demoting the last administrator
     */
    public function update(User $actor, User $user, array $data): User
    {
        // Check the TARGET before anything is written: the role check below
        // only covers what is being assigned, so without this a delegated
        // user administrator could reset an admin's password or email.
        // Changing the email or password of an account that also works in
        // other organizations needs an administrator of each of them.
        $changesAccount = ! empty($data['password'])
            || mb_strtolower((string) $data['email']) !== mb_strtolower((string) $user->email);
        RoleAssignmentGuard::authorizeTarget($user, $actor, $changesAccount);

        if ($changesAccount && ! $actor->is($user) && app(WarehouseAccessService::class)->seesMoreThan($user, $actor)) {
            abort(403, __('You cannot change the email or password of someone who can see warehouses you cannot.'));
        }

        $this->assertCanAssignRoles($data['role_ids'] ?? [], $actor, $data['role']);

        // Don't allow removing admin from the last admin
        if ($data['role'] !== 'admin' && $user->role === 'admin') {
            $adminCount = User::where('organization_id', $actor->organization_id)
                ->where('role', 'admin')
                ->count();

            if ($adminCount <= 1) {
                throw ValidationException::withMessages([
                    'role' => 'Cannot remove admin role from the last administrator.',
                ]);
            }
        }

        $updateData = [
            'name' => $data['name'],
            'role' => $data['role'],
        ];

        // A new address is stored lowercase. An unchanged one (ignoring case)
        // stays exactly as stored.
        if (mb_strtolower(trim((string) $data['email'])) !== mb_strtolower((string) $user->email)) {
            $updateData['email'] = mb_strtolower(trim((string) $data['email']));
        }

        if (! empty($data['password'])) {
            $updateData['password'] = Hash::make($data['password']);
        }

        DB::transaction(function () use ($user, $actor, $updateData, $data) {
            $user->update($updateData);

            // An administrator setting someone else's password is a reset on
            // their behalf: that user's API tokens are revoked too. (A user
            // changing their own password keeps their integrations.)
            if (isset($updateData['password']) && ! $actor->is($user)) {
                PersonalAccessToken::revokeWithMinted($user->tokens()->pluck('id')->all());
            }

            // Sync roles if provided
            if (isset($data['role_ids'])) {
                $this->logRoleSync($user, $actor, $user->roles()->sync($data['role_ids']));
                $user->forgetRoles();
            }
        });

        return $user;
    }

    /**
     * Record custom role assignments to the security log. `roles()->sync()`
     * writes the pivot directly, so no model event reports it.
     *
     * @param  array{attached: array<int, int>, detached: array<int, int>, updated: array<int, int>}  $changes
     */
    private function logRoleSync(User $user, User $actor, array $changes): void
    {
        if ($changes['attached'] === [] && $changes['detached'] === []) {
            return;
        }

        $names = Role::whereIn('id', array_merge($changes['attached'], $changes['detached']))->pluck('name', 'id');

        app(SecurityEventLogger::class)->record(SecurityEvent::USER_ROLES_SYNCED, $user, $actor, [
            'roles_added' => array_values(array_map(fn ($id) => $names[$id] ?? $id, $changes['attached'])),
            'roles_removed' => array_values(array_map(fn ($id) => $names[$id] ?? $id, $changes['detached'])),
        ]);

        // Attaching the Administrator system role makes the user an admin
        // just like the base role does, so admins are alerted the same way.
        // A base-role promotion is alerted by UserSecurityObserver instead.
        $grantsAdmin = Role::whereIn('id', $changes['attached'])->systemRole()->where('slug', 'system-administrator')->exists();
        if ($grantsAdmin && $user->role !== 'admin') {
            app(UserActivityAlertService::class)->notifyPromotedToAdmin($user, $actor);
        }
    }

    /**
     * Prevent privilege escalation through role assignment. The rules live in
     * RoleAssignmentGuard, which the user CSV import also uses.
     *
     * @param  array<int|string>  $roleIds
     */
    public function assertCanAssignRoles(array $roleIds, User $actor, ?string $baseRole = null): void
    {
        RoleAssignmentGuard::authorize($roleIds, $actor, $baseRole);
    }
}
