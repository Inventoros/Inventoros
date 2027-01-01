<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Auth;

use App\Domains\Organizations\Enums\SecurityEvent;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Services\AccountLoginLimiter;
use App\Domains\Organizations\Services\SecurityEventLogger;
use App\Domains\Sales\Models\Customer;
use App\Domains\Sales\Models\CustomerContact;
use App\Domains\Sales\Services\PortalKnownDevice;
use App\Domains\Sales\Support\PortalContext;
use App\Http\Controllers\Controller;
use App\Http\Middleware\Portal\AuthenticatePortalContact;
use App\Models\Scopes\OrganizationScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Sign-in and sign-out for customer portal contacts, on the `customer` guard.
 *
 * Sign-in is scoped to the portal's organization: the same email can be a
 * contact at several organizations, and each portal only accepts its own.
 * Attempts are throttled per organization + email + IP, and per account
 * (organization + email) whatever the address; a browser that signed in to
 * the account before is exempt from the per-account limit.
 */
class PortalLoginController extends Controller
{
    public const MAX_ATTEMPTS = 5;

    public const DECAY_SECONDS = 60;

    public function __construct(
        private readonly SecurityEventLogger $security,
        private readonly PortalKnownDevice $knownDevices,
    ) {}

    public function create(Request $request): Response
    {
        return Inertia::render('Portal/Auth/Login', [
            'status' => session('status'),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $organization = PortalContext::organization($request);

        $credentials = $request->validate([
            'email' => ['required', 'string', 'email', 'max:255'],
            'password' => ['required', 'string', 'max:255'],
        ]);

        $email = mb_strtolower(trim($credentials['email']));
        $this->ensureIsNotRateLimited($request, $organization, $email);

        $authenticated = Auth::guard('customer')->attempt([
            'organization_id' => $organization->id,
            'email' => $email,
            'password' => $credentials['password'],
            fn (Builder $query) => $this->eligible($query, $organization),
        ]);

        if (! $authenticated) {
            $this->recordFailure($organization, $email);

            throw ValidationException::withMessages([
                'email' => trans('auth.failed'),
            ]);
        }

        RateLimiter::clear($this->throttleKey($organization, $email, (string) $request->ip()));
        AccountLoginLimiter::forPortal($organization->id)->clear($email);
        $request->session()->regenerate();

        /** @var CustomerContact $contact */
        $contact = Auth::guard('customer')->user();
        AuthenticatePortalContact::rememberPassword($request, $contact);
        // This browser now knows the password, so the account's failed
        // sign-in budget no longer applies to it (see PortalKnownDevice).
        $this->knownDevices->markKnown($contact, $request);
        self::recordLogin($this->security, $contact);

        return redirect()->to($this->intended($request, $organization));
    }

    public function destroy(Request $request): RedirectResponse
    {
        $organization = PortalContext::organization($request);

        // Only the portal guard is signed out. The session itself is kept,
        // so a staff session in the same browser is not ended with it.
        Auth::guard('customer')->logout();
        $request->session()->forget(AuthenticatePortalContact::INTENDED_KEY);
        $request->session()->regenerateToken();

        return redirect()->route('portal.login', ['organization' => $organization->slug]);
    }

    /**
     * Stamp the sign-in and write it to the organization's security log.
     */
    public static function recordLogin(SecurityEventLogger $security, CustomerContact $contact, string $via = 'password'): void
    {
        $contact->forceFill(['last_login_at' => now()])->save();

        $security->record(
            SecurityEvent::PORTAL_LOGIN,
            $contact,
            null,
            ['customer_id' => $contact->customer_id, 'email' => $contact->email, 'via' => $via],
            "Customer portal sign-in by {$contact->name}",
        );
    }

    /**
     * Only contacts that have set a password, are not revoked, and belong to
     * an active, non-deleted customer of this organization can sign in.
     */
    private function eligible(Builder $query, Organization $organization): void
    {
        $query->whereNull('revoked_at')
            ->whereNotNull('password')
            ->whereIn('customer_id', Customer::withoutGlobalScope(OrganizationScope::class)
                ->where('organization_id', $organization->id)
                ->where('is_active', true)
                ->select('id'));
    }

    /**
     * Count this attempt against the per-address limit and the account's
     * budget (AccountLoginLimiter::forPortal(): 20 failures an hour for this
     * email at this organization, from any address), then ensure it is
     * within both. Counted before the password is checked, so requests sent
     * in parallel cannot all pass the check before the first failure is
     * recorded, and a spent budget costs no password hashing. A successful
     * sign-in clears both counts.
     *
     * @throws ValidationException
     */
    private function ensureIsNotRateLimited(Request $request, Organization $organization, string $email): void
    {
        $throttleKey = $this->throttleKey($organization, $email, (string) $request->ip());
        $account = AccountLoginLimiter::forPortal($organization->id);

        if (RateLimiter::hit($throttleKey, self::DECAY_SECONDS) > self::MAX_ATTEMPTS) {
            $seconds = RateLimiter::availableIn($throttleKey);
            $limit = 'address';
        } elseif (! $account->countAttempt($email) && ! $this->knownDevices->recognises($request, $organization->id, $email)) {
            // A browser that signed in to this account before is exempt, so
            // someone spending the budget cannot keep the contact out.
            $seconds = $account->secondsUntilAvailable($email);
            $limit = 'account';
        } else {
            return;
        }

        // Like staff sign-in, a refused attempt writes no failure row of its
        // own: the lockout, written once per window, is the trace, so guesses
        // from rotating addresses cannot grow the log without limit.
        $this->recordLockout($request, $organization, $email, $limit);

        throw ValidationException::withMessages([
            'email' => AccountLoginLimiter::lockoutMessage($seconds),
        ]);
    }

    private function recordFailure(Organization $organization, string $email): void
    {
        $contact = $this->contactFor($organization, $email);

        // Failures for an email that is no contact here are not tied to any
        // record; like staff sign-ins they are not written to the tenant log.
        if ($contact === null) {
            return;
        }

        $this->security->record(
            SecurityEvent::PORTAL_LOGIN_FAILED,
            $contact,
            null,
            ['customer_id' => $contact->customer_id, 'email' => $email],
        );
    }

    /**
     * Record a lockout at most once per throttle window: per account for the
     * account budget (so guesses from rotating addresses write one row, not
     * one each), per account and address for the per-address limit. An
     * email that is no contact here goes to the application log only.
     *
     * @param  'account'|'address'  $limit
     */
    private function recordLockout(Request $request, Organization $organization, string $email, string $limit): void
    {
        $scope = $limit === 'account' ? $email : $email.'|'.$request->ip();
        if (! Cache::add('security:portal-lockout:'.$organization->id.':'.$limit.':'.sha1($scope), true, SecurityEventLogger::LOCKOUT_THROTTLE_SECONDS)) {
            return;
        }

        $contact = $this->contactFor($organization, $email);
        if ($contact === null) {
            $this->security->recordUnknownAccount(SecurityEvent::PORTAL_LOCKOUT, $email);

            return;
        }

        $this->security->record(
            SecurityEvent::PORTAL_LOCKOUT,
            $contact,
            null,
            ['customer_id' => $contact->customer_id, 'email' => $email, 'limit' => $limit],
        );
    }

    private function contactFor(Organization $organization, string $email): ?CustomerContact
    {
        return CustomerContact::where('organization_id', $organization->id)
            ->where('email', $email)
            ->first();
    }

    /**
     * The portal page the contact was sent away from, if it belongs to this
     * portal; otherwise the dashboard. Never an off-portal URL.
     */
    private function intended(Request $request, Organization $organization): string
    {
        $dashboard = route('portal.dashboard', ['organization' => $organization->slug]);
        $intended = $request->session()->pull(AuthenticatePortalContact::INTENDED_KEY);

        if (is_string($intended) && ($intended === $dashboard || str_starts_with($intended, $dashboard.'/'))) {
            return $intended;
        }

        return $dashboard;
    }

    /**
     * The address is hashed so the key fits the database cache's
     * varchar(255) key column however long the submitted address is.
     */
    private function throttleKey(Organization $organization, string $email, string $ip): string
    {
        return 'portal-login|'.$organization->id.'|'.sha1(Str::transliterate($email)).'|'.$ip;
    }
}
