<?php

declare(strict_types=1);

namespace App\Domains\Organizations\Services;

use App\Domains\Organizations\Models\User;
use App\Domains\Organizations\Support\KnownDeviceCookie;
use Illuminate\Auth\Events\Login;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cookie as CookieJar;
use Symfony\Component\HttpFoundation\Cookie;

/**
 * Remembers browsers that have signed in to an account, so the account's
 * failed sign-in budget (AccountLoginLimiter) cannot keep its owner out.
 *
 * After every successful staff sign-in on the web the browser's one
 * known-devices cookie (long-lived, HTTP-only, encrypted like every
 * application cookie) gets a token for that account. Each token is an HMAC
 * of the user id and the stored password hash under the application key,
 * so it is worthless for any other account and stops working as soon as
 * the password changes (a password changed after a leak also drops every
 * browser the old password reached; the browser where users change their
 * own password gets a new entry, see markKnown()).
 *
 * The cookie keeps the MAX_ACCOUNTS accounts that signed in most recently,
 * newest first, so a shared station used by many people keeps one small
 * cookie instead of growing until the web server rejects its requests (see
 * KnownDeviceCookie, which the customer portal's PortalKnownDevice also uses
 * under its own cookie name).
 */
final class KnownSignInDevice
{
    public const COOKIE = 'known_devices';

    public const MAX_ACCOUNTS = KnownDeviceCookie::MAX_ACCOUNTS;

    public const LIFETIME_MINUTES = KnownDeviceCookie::LIFETIME_MINUTES;

    /**
     * The known-devices cookie for $request's browser after $user signed
     * in: $user's token first, then the other accounts it already held.
     */
    public function cookieFor(User $user, Request $request): Cookie
    {
        return $this->cookie()->with($request, $this->accountKey((string) $user->email), $this->token($user));
    }

    /**
     * Listens for sign-ins: a browser signed in by its remember-me cookie
     * becomes known like one that used the sign-in form. The remember-me
     * cookie only works while the password it was issued under is current,
     * so the browser has signed in with the current password before.
     */
    public function handleLogin(Login $event): void
    {
        if ($event->guard !== 'web' || ! $event->user instanceof User || ! Auth::guard('web')->viaRemember()) {
            return;
        }

        $this->markKnown($event->user, request());
    }

    /**
     * Sends $request's browser its known-devices cookie with a token for
     * $user's current password: after a sign-in, or after the user changed
     * their own password there (which leaves every other browser's entry
     * for the account invalid).
     */
    public function markKnown(User $user, Request $request): void
    {
        CookieJar::queue($this->cookieFor($user, $request));
    }

    /**
     * Whether $request comes from a browser that signed in to $email's
     * account before, with the account's current password.
     */
    public function recognises(Request $request, ?string $email): bool
    {
        $email = (string) $email;
        if (trim($email) === '') {
            return false;
        }

        $token = $this->cookie()->tokenFor($request, $this->accountKey($email));
        if ($token === null) {
            return false;
        }

        $user = User::where('email', $email)->first();

        return $user !== null && hash_equals($this->token($user), $token);
    }

    /** Identifies an account in the cookie without storing its email. */
    public function accountKey(string $email): string
    {
        return substr(KnownDeviceCookie::hmac('known-device-account|'.mb_strtolower(trim($email))), 0, 20);
    }

    private function token(User $user): string
    {
        return KnownDeviceCookie::hmac('known-device|'.$user->getKey().'|'.$user->getAuthPassword());
    }

    private function cookie(): KnownDeviceCookie
    {
        return new KnownDeviceCookie(self::COOKIE);
    }
}
