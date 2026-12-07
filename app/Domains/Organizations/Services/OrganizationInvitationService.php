<?php

declare(strict_types=1);

namespace App\Domains\Organizations\Services;

use App\Domains\Notifications\Services\NotificationService;
use App\Domains\Organizations\Enums\Permission;
use App\Domains\Organizations\Enums\SecurityEvent;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\OrganizationInvitation;
use App\Domains\Organizations\Models\OrganizationMembership;
use App\Domains\Organizations\Models\Role;
use App\Domains\Organizations\Models\User;
use App\Domains\Organizations\Support\RoleAssignmentGuard;
use App\Domains\Stock\Services\WarehouseAccessService;
use App\Mail\OrganizationInvitationEmail;
use App\Support\ApplicationUrl;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Throwable;

final class OrganizationInvitationService
{
    public function __construct(
        private readonly ActiveOrganization $active,
        private readonly OrganizationMembershipService $memberships,
        private readonly WarehouseAccessService $warehouses,
        private readonly SecurityEventLogger $security,
    ) {}

    public function invite(User $actor, string $email, ?string $name, string $role, array $roleIds = [], ?array $warehouseIds = null): OrganizationInvitation
    {
        $email = Str::lower(trim($email));

        return DB::transaction(function () use ($actor, $email, $name, $role, $roleIds, $warehouseIds) {
            $actor = $this->authorizeManager($actor);
            // Serialize first invitations too, when there is no pending row to lock yet.
            $organization = Organization::whereKey($actor->organization_id)->where('is_active', true)->lockForUpdate()->firstOrFail();
            $attributes = [
                'email' => $email, 'name' => $name, 'role' => $role,
                'role_ids' => array_values($roleIds), 'warehouse_ids' => $warehouseIds === null ? null : array_values($warehouseIds),
            ];
            Validator::make($attributes, [
                'email' => ['required', 'email', 'max:255'],
                'name' => ['nullable', 'string', 'max:255'],
                'role' => ['required', Rule::in(OrganizationMembershipService::ROLES)],
                'role_ids.*' => ['required', 'integer', 'distinct', Rule::exists('roles', 'id')],
                'warehouse_ids.*' => ['required', 'integer', 'distinct', Rule::exists('warehouses', 'id')->where('organization_id', $organization->id)->whereNull('deleted_at')],
            ])->validate();

            $invitation = OrganizationInvitation::pending()->where('organization_id', $organization->id)
                ->where('email', $email)->lockForUpdate()->first() ?? new OrganizationInvitation;
            $invitation->fill($attributes + ['organization_id' => $organization->id]);

            return $this->send($invitation, $actor);
        });
    }

    public function resend(User $actor, OrganizationInvitation $invitation): OrganizationInvitation
    {
        return DB::transaction(function () use ($actor, $invitation) {
            $actor = $this->authorizeManager($actor, $invitation);

            return $this->send($this->lockedPending($invitation), $actor);
        });
    }

    public function revoke(User $actor, OrganizationInvitation $invitation): void
    {
        DB::transaction(function () use ($actor, $invitation): void {
            $actor = $this->authorizeManager($actor, $invitation);
            $invitation = $this->lockedPending($invitation);
            // Only someone who could send this invitation may withdraw it.
            if ($reason = $this->grantViolation($actor, $invitation)) {
                throw new AuthorizationException(__($reason));
            }
            $this->markRevoked($invitation, $actor);
        });
    }

    private function send(OrganizationInvitation $invitation, User $actor): OrganizationInvitation
    {
        if ($reason = $this->grantViolation($actor, $invitation)) {
            throw new AuthorizationException(__($reason));
        }
        if ($this->warehouses->grantsMoreThan($actor, $invitation->warehouse_ids)) {
            throw ValidationException::withMessages(['warehouse_ids' => __('Choose at least one of your warehouses. Without one, this person could access every warehouse.')]);
        }

        $invitee = $this->accountFor($invitation);
        if ($invitee && $this->memberships->isMember($invitee, $invitation->organization_id)) {
            throw ValidationException::withMessages(['email' => __('This person is already a member of this organization.')]);
        }

        $token = Str::random(64);
        $days = (int) config('organizations.invitation_expires_days');
        $invitation->fill([
            'invited_by' => $actor->id,
            'token_hash' => hash('sha256', $token),
            'expires_at' => now()->addDays($days),
        ])->save();
        $url = ApplicationUrl::temporarySignedRoute('invitations.show', $invitation->expires_at, ['token' => $token]);
        // An unverified address proves nothing about who holds it.
        if ($invitee?->hasVerifiedEmail()) {
            NotificationService::createOrganizationInvitationNotification($invitee, $invitation);
        }

        $this->security->record(SecurityEvent::INVITATION_SENT, $invitation, $actor, organizationId: $invitation->organization_id);
        $locale = $invitee?->notification_preferences['preferences']['language'] ?? app()->getLocale();
        DB::afterCommit(function () use ($invitation, $actor, $url, $locale): void {
            try {
                Mail::to($invitation->email)->locale($locale)->queue(new OrganizationInvitationEmail($invitation, $url));
            } catch (Throwable $e) {
                // The invitation is already saved and can be resent.
                report($e);
                $invitation->emailFailed = true;

                return;
            }
            do_action('organization_invitation_sent', $invitation, $actor);
        });

        return $invitation;
    }

    public function findPending(string $token): ?OrganizationInvitation
    {
        return OrganizationInvitation::pending()->where('token_hash', hash('sha256', $token))
            ->whereHas('organization')->first();
    }

    /** @return Collection<int, OrganizationInvitation> */
    public function pendingFor(User $user): Collection
    {
        return OrganizationInvitation::pending()->where('email', Str::lower($user->email))
            ->whereHas('organization')->with('organization:id,name')->latest('id')->get();
    }

    /** Only the holder of a valid link may be directed to registration or sign-in. */
    public function needsAccount(OrganizationInvitation $invitation): bool
    {
        return $this->accountFor($invitation) === null;
    }

    private function accountFor(OrganizationInvitation $invitation): ?User
    {
        return User::whereRaw('LOWER(email) = ?', [$invitation->email])->first();
    }

    public function acceptAsExisting(OrganizationInvitation $invitation, User $user): OrganizationMembership
    {
        return DB::transaction(function () use ($invitation, $user) {
            $invitation = $this->lockedPending($invitation);
            $user = User::whereKey($user->id)->lockForUpdate()->firstOrFail();
            $this->assertRecipient($invitation, $user);
            if ($this->memberships->isMember($user, $invitation->organization_id)) {
                throw ValidationException::withMessages(['invitation' => __('This person is already a member of this organization.')]);
            }

            $inviter = $this->inviterForAcceptance($invitation);
            // Accepted before the membership exists: adding a member revokes
            // the invitations still pending for them.
            $invitation->update(['accepted_at' => now(), 'accepted_user_id' => $user->id]);
            $membership = $this->memberships->add($invitation->organization, $user, $invitation->role, $inviter);
            $this->finishAcceptance($invitation, $user, $inviter);

            return $membership;
        });
    }

    public function acceptAsNew(OrganizationInvitation $invitation, string $name, string $password): User
    {
        return DB::transaction(function () use ($invitation, $name, $password) {
            $invitation = $this->lockedPending($invitation);
            $inviter = $this->inviterForAcceptance($invitation);
            $user = $this->accountFor($invitation);
            if ($user === null) {
                // Accepted before the account exists: creating one revokes the
                // invitations still pending for it.
                $invitation->update(['accepted_at' => now()]);
                // Another organization might invite the same address concurrently.
                $user = User::query()->lockForUpdate()->createOrFirst(['email' => $invitation->email], [
                    'name' => $name, 'password' => $password, 'role' => $invitation->role,
                    'organization_id' => $invitation->organization_id,
                ]);
            }
            if (! $user->wasRecentlyCreated) {
                throw ValidationException::withMessages(['invitation' => __('Sign in with the invited email address.')]);
            }

            $user->markEmailAsVerified();
            // Guest registration does not trigger the authenticated user-created audit.
            if (auth()->guest()) {
                $this->security->record(SecurityEvent::USER_CREATED, $user, $inviter, [
                    'email' => $user->email, 'role' => $user->role,
                ], organizationId: $invitation->organization_id);
                DB::afterCommit(fn () => app(UserActivityAlertService::class)->notifyUserCreated($user, $inviter));
            }
            $this->finishAcceptance($invitation, $user, $inviter);

            return $user;
        });
    }

    private function inviterForAcceptance(OrganizationInvitation $invitation): User
    {
        $inviter = $invitation->invited_by === null ? null : $this->active->userIn($invitation->invited_by, $invitation->organization_id);
        $namedWarehouses = (bool) $invitation->warehouse_ids;
        if ($invitation->warehouse_ids !== null) {
            $invitation->warehouse_ids = DB::table('warehouses')->where('organization_id', $invitation->organization_id)
                ->whereNull('deleted_at')->whereIn('id', $invitation->warehouse_ids)->pluck('id')->all();
        }
        // No warehouses means every warehouse, so an invitation that named some
        // must not be accepted once they are all gone.
        if (($namedWarehouses && $invitation->warehouse_ids === [])
            || $inviter === null || ! $inviter->hasPermission(Permission::MANAGE_MEMBERS)
            || $this->warehouses->grantsMoreThan($inviter, $invitation->warehouse_ids)
            || Role::whereKey($invitation->role_ids)->count() !== count($invitation->role_ids)
            || $this->grantViolation($inviter, $invitation)) {
            throw ValidationException::withMessages(['invitation' => __('Ask for a new invitation.')]);
        }

        return $inviter;
    }

    private function finishAcceptance(OrganizationInvitation $invitation, User $user, User $inviter): void
    {
        $this->memberships->syncAccess($invitation->organization, $user, $invitation->role_ids, $invitation->warehouse_ids, $inviter);
        $invitation->update(['accepted_at' => now(), 'accepted_user_id' => $user->id]);
        $this->security->record(SecurityEvent::INVITATION_ACCEPTED, $invitation, $user, organizationId: $invitation->organization_id);
        DB::afterCommit(fn () => do_action('organization_invitation_accepted', $invitation, $user));
    }

    public function decline(OrganizationInvitation $invitation, User $user): void
    {
        DB::transaction(function () use ($invitation, $user): void {
            $invitation = $this->lockedPending($invitation);
            $this->assertRecipient($invitation, $user);
            $this->markRevoked($invitation, $user);
        });
    }

    private function markRevoked(OrganizationInvitation $invitation, User $actor): void
    {
        $invitation->update(['revoked_at' => now()]);
        $this->security->record(SecurityEvent::INVITATION_REVOKED, $invitation, $actor, organizationId: $invitation->organization_id);
        DB::afterCommit(fn () => do_action('organization_invitation_revoked', $invitation, $actor));
    }

    private function lockedPending(OrganizationInvitation $invitation): OrganizationInvitation
    {
        // Check the token generation under the lock, in case a resend raced the link lookup.
        return OrganizationInvitation::pending()->where('organization_id', $invitation->organization_id)
            ->whereKey($invitation->id)->where('token_hash', $invitation->token_hash)->lockForUpdate()->firstOrFail();
    }

    private function assertRecipient(OrganizationInvitation $invitation, User $user): void
    {
        abort_unless($invitation->email === Str::lower($user->email), 404);
    }

    private function authorizeManager(User $actor, ?OrganizationInvitation $invitation = null): User
    {
        abort_if($invitation && $actor->organization_id !== $invitation->organization_id, 404);
        $manager = $this->active->userIn($actor->id, (int) $actor->organization_id);
        $token = $actor->currentAccessToken();
        if ($manager !== null && $token !== null) {
            $manager->withAccessToken($token);
        }
        if ($manager === null || $manager->organization_id !== $actor->organization_id
            || ! $manager->hasPermission(Permission::MANAGE_MEMBERS)
            || ! TokenAbilities::tokenAllows($token)(Permission::MANAGE_MEMBERS->value)) {
            throw new AuthorizationException;
        }

        return $manager;
    }

    private function grantViolation(User $actor, OrganizationInvitation $invitation): ?string
    {
        $reason = RoleAssignmentGuard::violation($invitation->role_ids, $actor, $invitation->role);
        if ($reason !== null || $invitation->warehouse_ids === null) {
            return $reason;
        }

        $allowed = $this->warehouses->accessibleWarehouseIds($actor);
        if (! $actor->hasPermission(Permission::MANAGE_WAREHOUSE_USERS)
            || ! TokenAbilities::tokenAllows($actor->currentAccessToken())(Permission::MANAGE_WAREHOUSE_USERS->value)
            || ($allowed !== null && array_diff($invitation->warehouse_ids, $allowed) !== [])) {
            return 'You cannot grant this warehouse access.';
        }

        return null;
    }
}
