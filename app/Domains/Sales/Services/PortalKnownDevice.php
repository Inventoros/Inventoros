<?php

declare(strict_types=1);

namespace App\Domains\Sales\Services;

use App\Domains\Organizations\Support\KnownDeviceCookie;
use App\Domains\Sales\Models\CustomerContact;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie as CookieJar;
use Symfony\Component\HttpFoundation\Cookie;

/**
 * Remembers browsers that have signed in to a customer portal account, so
 * the account's failed sign-in budget (AccountLoginLimiter::forPortal())
 * cannot keep the contact out. The portal's counterpart of the staff
 * KnownSignInDevice, in its own cookie, so staff and portal sign-ins on one
 * browser never push each other's entries out.
 *
 * An account is one email at one organization: the same person can be a
 * contact at several organizations, and each is a separate account. Each
 * token is an HMAC of the contact id and the stored password hash under the
 * application key, so it is worthless for any other contact and stops
 * working as soon as the password changes.
 */
final class PortalKnownDevice
{
    public const COOKIE = 'portal_known_devices';

    /**
     * Sends $request's browser its portal known-devices cookie with a token
     * for $contact's current password: after a sign-in, or after the
     * contact set their password through an invitation there.
     */
    public function markKnown(CustomerContact $contact, Request $request): void
    {
        CookieJar::queue($this->cookieFor($contact, $request));
    }

    public function cookieFor(CustomerContact $contact, Request $request): Cookie
    {
        return $this->cookie()->with(
            $request,
            $this->accountKey((int) $contact->organization_id, (string) $contact->email),
            $this->token($contact),
        );
    }

    /**
     * Whether $request comes from a browser that signed in to the portal
     * account of $email at $organizationId before, with its current password.
     */
    public function recognises(Request $request, int $organizationId, ?string $email): bool
    {
        $email = mb_strtolower(trim((string) $email));
        if ($email === '') {
            return false;
        }

        $token = $this->cookie()->tokenFor($request, $this->accountKey($organizationId, $email));
        if ($token === null) {
            return false;
        }

        $contact = CustomerContact::where('organization_id', $organizationId)
            ->where('email', $email)
            ->whereNotNull('password')
            ->first();

        return $contact !== null && hash_equals($this->token($contact), $token);
    }

    /** Identifies an account in the cookie without storing its email. */
    public function accountKey(int $organizationId, string $email): string
    {
        return substr(KnownDeviceCookie::hmac('portal-known-device-account|'.$organizationId.'|'.mb_strtolower(trim($email))), 0, 20);
    }

    private function token(CustomerContact $contact): string
    {
        return KnownDeviceCookie::hmac('portal-known-device|'.$contact->getKey().'|'.$contact->getAuthPassword());
    }

    private function cookie(): KnownDeviceCookie
    {
        return new KnownDeviceCookie(self::COOKIE);
    }
}
