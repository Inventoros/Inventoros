<?php

declare(strict_types=1);

namespace App\Domains\Organizations\Services;

use Illuminate\Support\Facades\RateLimiter;

/**
 * A failed sign-in budget per account (the lowercased email), shared by the
 * web and API sign-in and independent of the client's address.
 *
 * The per-address limits stop one client hammering the sign-in form. This
 * one stops a client that can change its address (many addresses, or
 * forwarded headers through a trusted proxy) from guessing one account's
 * password without limit. Spending it only pauses sign-in for that email
 * until the window ends; it never locks the account permanently. Unknown
 * emails are counted the same way, so the limit does not reveal which
 * emails have accounts.
 */
final class AccountLoginLimiter
{
    public const MAX_FAILURES = 20;

    public const DECAY_SECONDS = 3600;

    /**
     * @param  string  $prefix  The cache key prefix, which names the set of
     *                          accounts the budget is kept for (staff by
     *                          default; see forPortal()).
     */
    public function __construct(private readonly string $prefix = 'login-account:') {}

    /**
     * The same budget for one organization's customer portal contacts, kept
     * under its own keys: a contact never shares a budget with a staff user,
     * or with a contact at another organization, who has the same email.
     */
    public static function forPortal(int $organizationId): self
    {
        return new self('portal-login-account:'.$organizationId.':');
    }

    /**
     * Count one sign-in attempt for $email, before its password is checked,
     * and say whether it is still within the budget. Counting first means
     * requests sent in parallel cannot all pass the check before the first
     * failure is recorded (the increment is atomic on the database and
     * Redis cache stores). A successful sign-in clears the count, so only
     * failures use the budget up. Attempts over the budget are counted too,
     * but they never extend the window.
     */
    public function countAttempt(?string $email): bool
    {
        return RateLimiter::hit($this->key($email), self::DECAY_SECONDS) <= self::MAX_FAILURES;
    }

    public function clear(?string $email): void
    {
        RateLimiter::clear($this->key($email));
    }

    public function secondsUntilAvailable(?string $email): int
    {
        return max(1, RateLimiter::availableIn($this->key($email)));
    }

    /**
     * Whether the budget for $email is spent, without counting an attempt.
     * (A count whose window has already ended is dropped on the way.)
     */
    public function isSpent(?string $email): bool
    {
        return RateLimiter::tooManyAttempts($this->key($email), self::MAX_FAILURES);
    }

    /**
     * "Too many sign-in attempts. Try again in 3 minutes.", in the current
     * language's plural form. For every sign-in lockout, per account or
     * per address.
     */
    public static function lockoutMessage(int $seconds): string
    {
        return self::lockoutText((int) ceil(max(1, $seconds) / 60));
    }

    public static function lockoutText(int $minutes): string
    {
        $minutes = max(1, $minutes);

        return trans_choice('Too many sign-in attempts. Try again in :minutes minute.|Too many sign-in attempts. Try again in :minutes minutes.', $minutes, ['minutes' => $minutes]);
    }

    private function key(?string $email): string
    {
        return $this->prefix.sha1(mb_strtolower(trim((string) $email)));
    }
}
