<?php

declare(strict_types=1);

namespace App\Domains\Organizations\Services;

use App\Domains\Organizations\Enums\SecurityEvent;
use App\Domains\Organizations\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

/**
 * Checks the current password a signed-in user types again before a
 * sensitive change (confirm-password, changing the password or sign-in
 * email, minting an API token, enabling or disabling two-factor, deleting
 * the account, resetting stock).
 *
 * These checks are step-up authentication: they stop someone holding a
 * borrowed session from turning it into lasting control. So wrong passwords
 * share one failure budget per account, across every such endpoint and
 * independent of IP, and each one is recorded as a security event. The
 * request that first finds the budget spent is recorded as a lockout and
 * tells the account owner and opted-in administrators, once per window; the
 * session itself is left alone, so a mistyping owner is not signed out. The
 * budget is separate from sign-in: running it out never stops the owner
 * signing in, and an administrator setting another user's password is not
 * a check of their own password.
 */
final class PasswordReconfirmation
{
    public const MAX_FAILURES = 5;

    public const DECAY_SECONDS = 900;

    public function __construct(
        private readonly SecurityEventLogger $logger,
        private readonly UserActivityAlertService $alerts,
    ) {}

    /**
     * Null when $password is $user's current password, otherwise the error
     * to show: the lockout message while the budget is spent, else
     * $wrongPasswordMessage.
     */
    public function check(User $user, mixed $password, ?string $wrongPasswordMessage = null): ?string
    {
        $key = $this->key($user);

        // Counted before the hash check, so parallel guesses cannot all slip
        // in before the first failure is recorded.
        $attempts = RateLimiter::hit($key, self::DECAY_SECONDS);

        if ($attempts > self::MAX_FAILURES) {
            // Only the hit that first goes over the budget: the counter is
            // atomic, so parallel requests cannot both see this number.
            if ($attempts === self::MAX_FAILURES + 1) {
                $this->logger->record(SecurityEvent::PASSWORD_CHECK_LOCKED, $user, $user, $this->context());
                $this->alerts->notifyPasswordCheckLocked($user);
            }

            return $this->lockoutMessage($user);
        }

        if (is_string($password) && $password !== '' && Hash::check($password, (string) $user->getAuthPassword())) {
            RateLimiter::clear($key);

            return null;
        }

        $this->logger->record(SecurityEvent::PASSWORD_CHECK_FAILED, $user, $user, $this->context());

        return $wrongPasswordMessage ?? __('validation.current_password');
    }

    /**
     * Like check(), but throws a validation error on $field.
     *
     * @throws ValidationException
     */
    public function verify(User $user, mixed $password, string $field = 'password', ?string $wrongPasswordMessage = null): void
    {
        $error = $this->check($user, $password, $wrongPasswordMessage);

        if ($error !== null) {
            throw ValidationException::withMessages([$field => $error]);
        }
    }

    public function lockoutMessage(User $user): string
    {
        return self::lockoutText((int) ceil(max(1, RateLimiter::availableIn($this->key($user))) / 60));
    }

    /** "Too many attempts. Try again in 3 minutes.", in the current language's plural form. */
    public static function lockoutText(int $minutes): string
    {
        $minutes = max(1, $minutes);

        return trans_choice('Too many attempts. Try again in :minutes minute.|Too many attempts. Try again in :minutes minutes.', $minutes, ['minutes' => $minutes]);
    }

    /**
     * Where the check happened. Never the password itself.
     *
     * @return array<string, string|null>
     */
    private function context(): array
    {
        $request = app()->bound('request') ? app('request') : null;

        return [
            'route' => $request?->route()?->getName(),
            'method' => $request?->method(),
            'path' => $request ? '/'.ltrim($request->path(), '/') : null,
        ];
    }

    private function key(User $user): string
    {
        return 'password-reconfirmation:'.$user->getKey();
    }
}
