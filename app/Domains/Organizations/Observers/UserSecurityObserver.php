<?php

declare(strict_types=1);

namespace App\Domains\Organizations\Observers;

use App\Domains\Organizations\Enums\SecurityEvent;
use App\Domains\Organizations\Models\User;
use App\Domains\Organizations\Services\SecurityEventLogger;
use App\Domains\Organizations\Services\UserActivityAlertService;
use App\Notifications\EmailChangedNotice;
use App\Notifications\PasswordChangedNotice;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;

/**
 * Records account creation, base-role changes, password changes and sign-in
 * email changes to the security log, triggers the matching admin alerts and
 * tells the account holder about a changed password or email.
 *
 * Covers every write path (admin users page, organization settings, API,
 * GraphQL) because it listens on the model rather than a controller. Account
 * creation, role changes and password changes are recorded only when an
 * authenticated actor made them: installer seeding and self-registration
 * create the organization's first account, which nobody else needs to be told
 * about; a password written with nobody signed in is a completed reset (logged
 * as auth.password_reset) or the hash being upgraded at sign-in, where the
 * password itself is unchanged.
 */
final class UserSecurityObserver
{
    public function __construct(
        private readonly SecurityEventLogger $logger,
        private readonly UserActivityAlertService $alerts,
    ) {}

    public function created(User $user): void
    {
        $actor = auth()->user();
        if (! $actor instanceof User || ! $user->organization_id) {
            return;
        }

        $this->logger->record(SecurityEvent::USER_CREATED, $user, $actor, [
            'email' => $user->email,
            'role' => $user->role,
        ]);

        $this->alerts->notifyUserCreated($user, $actor);
    }

    public function updated(User $user): void
    {
        $actor = auth()->user();
        $actor = $actor instanceof User ? $actor : null;

        if ($user->wasChanged('email')) {
            $this->emailChanged($user, $actor);
        }

        if ($actor !== null && $user->wasChanged('password')) {
            $this->passwordChanged($user, $actor);
        }

        if ($actor !== null && $user->wasChanged('role')) {
            $this->roleChanged($user, $actor);
        }
    }

    /**
     * No password data is recorded or mailed: the event says who set it.
     * When the sign-in email changed in the same save, the previous address
     * is told too, so moving the account and setting its password at once
     * cannot keep the owner from hearing about the new password.
     */
    private function passwordChanged(User $user, User $actor): void
    {
        $this->logger->record(SecurityEvent::PASSWORD_CHANGED, $user, $actor);

        $changedBy = $actor->is($user) ? null : $actor->name;
        $locale = $this->localeFor($user);

        $this->sendNotice($user, PasswordChangedNotice::class, fn () => $user->notify(
            (new PasswordChangedNotice($changedBy, now()))->locale($locale),
        ));

        $previous = (string) $user->getOriginal('email');
        if ($user->wasChanged('email') && $previous !== '') {
            $this->sendNotice($user, PasswordChangedNotice::class, fn () => Notification::route('mail', $previous)->notify(
                (new PasswordChangedNotice($changedBy, now(), $user->name, $previous))->locale($locale),
            ));
        }
    }

    /**
     * The notice goes to the address the account had before, so moving the
     * account to another mailbox cannot hide the change from its owner.
     */
    private function emailChanged(User $user, ?User $actor): void
    {
        $previous = (string) $user->getOriginal('email');

        $this->logger->record(SecurityEvent::EMAIL_CHANGED, $user, $actor, [
            'old_email' => $previous,
            'new_email' => $user->email,
        ]);

        if ($previous === '') {
            return;
        }

        $this->sendNotice($user, EmailChangedNotice::class, fn () => Notification::route('mail', $previous)->notify((new EmailChangedNotice(
            $previous,
            now(),
            $actor === null || $actor->is($user) ? null : $actor->name,
        ))->locale($this->localeFor($user))));
    }

    /**
     * Sends a notice once the change is committed (at once when no
     * transaction is open). A notice that cannot be sent, such as a broken
     * mail setup with a synchronous queue, is logged and never fails the
     * change it is about, which is already saved and recorded.
     *
     * @param  class-string  $notice
     */
    private function sendNotice(User $user, string $notice, \Closure $send): void
    {
        $userId = $user->getKey();

        $user->getConnection()->afterCommit(static function () use ($notice, $send, $userId): void {
            try {
                $send();
            } catch (\Throwable $e) {
                Log::warning('Account change notice could not be sent', [
                    'notice' => class_basename($notice),
                    'user_id' => $userId,
                    'error' => $e->getMessage(),
                ]);
            }
        });
    }

    private function roleChanged(User $user, User $actor): void
    {
        $oldRole = $user->getOriginal('role');
        $newRole = $user->role;

        $this->logger->record(SecurityEvent::USER_ROLE_CHANGED, $user, $actor, [
            'old_role' => $oldRole,
            'new_role' => $newRole,
        ]);

        if ($newRole === 'admin' && $oldRole !== 'admin') {
            $this->alerts->notifyPromotedToAdmin($user, $actor);
        }
    }

    /**
     * The language the account holder chose, else the application default.
     */
    private function localeFor(User $user): string
    {
        $language = $user->notification_preferences['preferences']['language'] ?? null;

        return is_string($language) && $language !== '' ? $language : (string) config('app.locale');
    }
}
