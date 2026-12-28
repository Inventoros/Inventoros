<?php

declare(strict_types=1);

namespace App\Domains\Organizations\Services;

use App\Domains\Organizations\Models\User;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Cookie;

/**
 * Remembers browsers that have signed in to an account, so the account's
 * failed sign-in budget (AccountLoginLimiter) cannot keep its owner out.
 *
 * After every successful staff sign-in on the web the browser gets a
 * long-lived, HTTP-only cookie for that account. Its value is an HMAC of
 * the user id and the stored password hash under the application key, so
 * it is worthless for any other account and stops working as soon as the
 * password changes (a password changed after a leak also drops every
 * browser the old password reached). The cookie is also encrypted, like
 * every application cookie.
 *
 * Each account gets its own cookie, named after a keyed hash of the email,
 * so several people signing in on one shared station keep theirs.
 */
final class KnownSignInDevice
{
    public const COOKIE_PREFIX = 'known_device_';

    /** 180 days. */
    public const LIFETIME_MINUTES = 259200;

    public function cookieFor(User $user, Request $request): Cookie
    {
        $secure = config('session.secure');

        return cookie(
            $this->cookieName((string) $user->email),
            $this->token($user),
            self::LIFETIME_MINUTES,
            '/',
            config('session.domain'),
            $secure === null ? $request->isSecure() : (bool) $secure,
            true,
            false,
            'lax',
        );
    }

    /**
     * Whether $request comes from a browser that signed in to $email's
     * account before, with the account's current password.
     */
    public function recognises(Request $request, ?string $email): bool
    {
        $email = (string) $email;
        $value = $request->cookie($this->cookieName($email));

        if (! is_string($value) || $value === '' || trim($email) === '') {
            return false;
        }

        $user = User::where('email', $email)->first();

        return $user !== null && hash_equals($this->token($user), $value);
    }

    public function cookieName(string $email): string
    {
        return self::COOKIE_PREFIX.substr(hash_hmac('sha256', 'device-cookie|'.mb_strtolower(trim($email)), $this->key()), 0, 20);
    }

    private function token(User $user): string
    {
        return hash_hmac('sha256', 'known-device|'.$user->getKey().'|'.$user->getAuthPassword(), $this->key());
    }

    private function key(): string
    {
        return (string) config('app.key');
    }
}
