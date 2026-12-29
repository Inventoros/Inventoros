<?php

declare(strict_types=1);

namespace App\Domains\Organizations\Services;

use App\Domains\Organizations\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use PragmaRX\Google2FA\Google2FA;

/**
 * Second-factor checks shared by the web challenge and the API login.
 *
 * - A per-account failure budget for TOTP and recovery codes, independent of
 *   the caller's IP, so spreading guesses over many clients does not help.
 *   It is only reachable after the password step, so nobody without the
 *   password can lock an account's second factor.
 * - One-time TOTP codes: the timestep of the last accepted code is stored and
 *   only a newer code is accepted afterwards.
 */
final class TwoFactorVerifier
{
    public const MAX_FAILURES = 5;

    public const DECAY_SECONDS = 900;

    /** checkTotp() results. */
    public const TOTP_ACCEPTED = 'accepted';

    /** A real code that was already accepted (or is older than one that was). Not a failure. */
    public const TOTP_REPLAYED = 'replayed';

    public const TOTP_INVALID = 'invalid';

    public const REPLAY_MESSAGE = 'This code was already used; wait for the next one.';

    /**
     * Count one TOTP or recovery-code attempt, before the code is checked,
     * and say whether it is still within the budget. Counting first means
     * codes sent in parallel cannot all pass the check before the first
     * failure is recorded. Success clears the count (clearFailures()), and
     * a replayed code gives its count back (uncountAttempt()), so only
     * wrong codes use the budget up.
     */
    public function countAttempt(User $user): bool
    {
        return RateLimiter::hit($this->key($user), self::DECAY_SECONDS) <= self::MAX_FAILURES;
    }

    /** Give back an attempt counted by countAttempt() that was not a guess (a replayed code). */
    public function uncountAttempt(User $user): void
    {
        RateLimiter::decrement($this->key($user), self::DECAY_SECONDS);
    }

    public function tooManyFailures(User $user): bool
    {
        return RateLimiter::tooManyAttempts($this->key($user), self::MAX_FAILURES);
    }

    public function secondsUntilUnlocked(User $user): int
    {
        return max(1, RateLimiter::availableIn($this->key($user)));
    }

    public function lockoutMessage(User $user): string
    {
        // The second factor is part of signing in, so it uses the sign-in wording.
        return AccountLoginLimiter::lockoutMessage($this->secondsUntilUnlocked($user));
    }

    public function recordFailure(User $user): void
    {
        RateLimiter::hit($this->key($user), self::DECAY_SECONDS);
    }

    public function clearFailures(User $user): void
    {
        RateLimiter::clear($this->key($user));
    }

    /**
     * Check a TOTP code against the user's stored secret. An accepted code's
     * timestep is persisted, so neither it nor an older code is accepted
     * again; such a code is reported as replayed (the owner just has to wait
     * for the next code) rather than invalid, so it is not a failure.
     *
     * @return self::TOTP_*
     */
    public function checkTotp(User $user, string $code): string
    {
        return DB::transaction(function () use ($user, $code): string {
            $locked = $user->newQuery()->lockForUpdate()->findOrFail($user->getKey());

            if (! $locked->two_factor_secret) {
                return self::TOTP_INVALID;
            }

            $google2fa = new Google2FA;
            $secret = decrypt($locked->two_factor_secret);
            $timestep = $google2fa->verifyKeyNewer($secret, $code, (int) ($locked->two_factor_last_used_timestep ?? 0));

            if (! is_int($timestep)) {
                return $google2fa->verifyKey($secret, $code) ? self::TOTP_REPLAYED : self::TOTP_INVALID;
            }

            // Bookkeeping only: no model events, so a sign-in does not show
            // up as a profile change in the activity log.
            $locked->forceFill(['two_factor_last_used_timestep' => $timestep])->saveQuietly();

            return self::TOTP_ACCEPTED;
        });
    }

    /**
     * The timestep of a code just verified against a secret that is not yet
     * stored (enabling two-factor), so that code cannot be replayed at sign-in.
     */
    public function timestepOf(string $secret, string $code): ?int
    {
        $timestep = (new Google2FA)->verifyKeyNewer($secret, $code, 0);

        return is_int($timestep) ? $timestep : null;
    }

    private function key(User $user): string
    {
        return 'two-factor-failures:'.$user->getKey();
    }
}
