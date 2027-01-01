<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Domains\Organizations\Enums\Permission;
use App\Domains\Organizations\Enums\SecurityEvent;
use App\Domains\Organizations\Models\PersonalAccessToken;
use App\Domains\Organizations\Models\User;
use App\Domains\Organizations\Services\AccountLoginLimiter;
use App\Domains\Organizations\Services\ActiveOrganization;
use App\Domains\Organizations\Services\OrganizationMembershipService;
use App\Domains\Organizations\Services\SecurityEventLogger;
use App\Domains\Organizations\Services\TwoFactorVerifier;
use App\Http\Controllers\Auth\TwoFactorController;
use App\Http\Controllers\Controller;
use App\Http\Middleware\CheckApiPermission;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Lockout;
use Illuminate\Auth\Events\Login;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * @tags Authentication
 */
class AuthController extends Controller
{
    /**
     * Handle API login request.
     *
     * @unauthenticated
     *
     * @param  Request  $request  The incoming HTTP request containing credentials
     *
     * @throws ValidationException
     */
    public function login(Request $request): JsonResponse
    {
        $request->validate([
            'email' => ['required', 'string', 'email'],
            'password' => ['required', 'string'],
            'device_name' => ['nullable', 'string', 'max:255'],
            'code' => ['nullable', 'string'],
            'recovery_code' => ['nullable', 'string'],
            // Bind the token to another organization the user belongs to
            // (default: their home organization).
            'organization_id' => ['nullable', 'integer', 'min:1'],
        ]);

        // Besides the per-address route limit, wrong passwords are limited per
        // account (shared with the web sign-in), whatever the client address.
        // The attempt is counted before the password is checked, so requests
        // sent in parallel cannot all pass the check; success clears it.
        $account = app(AccountLoginLimiter::class);
        $email = (string) $request->input('email');

        if (! $account->countAttempt($email)) {
            event(new Lockout($request));
            $seconds = $account->secondsUntilAvailable($email);

            throw new ThrottleRequestsException(
                AccountLoginLimiter::lockoutMessage($seconds),
                null,
                ['Retry-After' => $seconds],
            );
        }

        // Whatever capitals were typed, as on the web sign-in (SQLite and
        // PostgreSQL compare text case-sensitively). An exact match wins
        // should two older accounts differ only in capitals; otherwise such
        // an address matches neither.
        $matches = User::query()->whereRaw('LOWER(email) = ?', [mb_strtolower(trim($email))])->limit(2)->get();
        $user = $matches->first(fn (User $candidate) => $candidate->email === $email)
            ?? ($matches->count() === 1 ? $matches->first() : null);

        // An unknown email still costs one password hash, the same work as
        // checking a wrong password, so response time does not reveal which
        // emails have accounts.
        if (! $user) {
            Hash::make((string) $request->password);
        }

        if (! $user || ! Hash::check($request->password, $user->password)) {
            // Same event the web guard fires, so API sign-in failures reach the
            // security log and failed-login alerts. Only the email is passed.
            event(new Failed('sanctum', $user, ['email' => (string) $request->email]));

            throw ValidationException::withMessages([
                'email' => ['The provided credentials are incorrect.'],
            ]);
        }

        $account->clear($email);

        if ($user->two_factor_enabled) {
            $this->verifyTwoFactor($request, $user);
        }

        // Checked after the password (and second factor), so membership of an
        // organization is never disclosed to someone without the credentials.
        if ($request->filled('organization_id')
            && ! app(ActiveOrganization::class)->activate($user, (int) $request->input('organization_id'))) {
            throw ValidationException::withMessages([
                'organization_id' => ['You are not a member of that organization.'],
            ]);
        }

        // A disabled home organization issues no tokens.
        if (! $request->filled('organization_id') && $user->homeOrganizationId() !== null
            && ! app(ActiveOrganization::class)->activate($user, $user->homeOrganizationId())) {
            throw ValidationException::withMessages([
                'organization_id' => ['Your organization is disabled. Sign in to another organization you belong to.'],
            ]);
        }

        event(new Login('sanctum', $user, false));

        // A sign-in token expires; sign in again for a new one.
        $deviceName = $request->device_name ?? 'api-token';
        $token = $user->createToken($deviceName, ['*'], now()->addDays(max(1, (int) config('auth.api_login_token_days', 30))));

        return response()->json([
            'message' => 'Login successful',
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'role' => $user->role,
                'organization_id' => $user->organization_id,
            ],
            'token' => $token->plainTextToken,
            'token_type' => 'Bearer',
            'expires_at' => $token->accessToken->expires_at?->toIso8601String(),
        ]);
    }

    /**
     * Verify the second factor for an API login attempt.
     *
     * Throws ValidationException so the request rolls up to the standard
     * 422 response without ever issuing a Sanctum token.
     */
    protected function verifyTwoFactor(Request $request, User $user): void
    {
        $verifier = app(TwoFactorVerifier::class);

        // One failure budget per account, shared with the web challenge, so
        // spreading guesses over many client IPs does not help. Each attempt
        // is counted before its code is checked, so parallel guesses cannot
        // overshoot it. A valid recovery code still works while locked out,
        // so someone holding only the password cannot keep the owner out.
        $lockout = fn () => new ThrottleRequestsException($verifier->lockoutMessage($user), null, [
            'Retry-After' => $verifier->secondsUntilUnlocked($user),
        ]);

        if ($request->filled('recovery_code')) {
            $lockedOut = ! $verifier->countAttempt($user);
            $matched = false;

            DB::transaction(function () use ($user, $request, &$matched) {
                $locked = $user->newQuery()->lockForUpdate()->findOrFail($user->getKey());

                $storedJson = $locked->two_factor_recovery_codes
                    ? decrypt($locked->two_factor_recovery_codes)
                    : '[]';
                $storedCodes = json_decode($storedJson, true) ?: [];

                $key = TwoFactorController::findAndConsumeRecoveryCode(
                    (string) $request->input('recovery_code'),
                    $storedCodes
                );

                if ($key === null) {
                    return; // $matched stays false
                }

                $locked->forceFill([
                    'two_factor_recovery_codes' => encrypt(json_encode(array_values($storedCodes))),
                ])->save();
                $matched = true;
            });

            if (! $matched) {
                app(SecurityEventLogger::class)->record(SecurityEvent::TWO_FACTOR_FAILED, $user, $user, ['method' => 'recovery_code', 'guard' => 'sanctum']);

                if ($lockedOut) {
                    throw $lockout();
                }

                throw ValidationException::withMessages([
                    'recovery_code' => ['The provided recovery code is invalid.'],
                ]);
            }

            $verifier->clearFailures($user);

            return;
        }

        $code = $request->input('code');
        if (! $code) {
            throw ValidationException::withMessages([
                'code' => ['Two-factor authentication code is required.'],
            ]);
        }

        if (! $verifier->countAttempt($user)) {
            throw $lockout();
        }

        $result = $verifier->checkTotp($user, (string) $code);

        // A code that was already used is not a guess: its count is given back.
        if ($result === TwoFactorVerifier::TOTP_REPLAYED) {
            $verifier->uncountAttempt($user);

            throw ValidationException::withMessages([
                'code' => [TwoFactorVerifier::REPLAY_MESSAGE],
            ]);
        }

        if ($result !== TwoFactorVerifier::TOTP_ACCEPTED) {
            app(SecurityEventLogger::class)->record(SecurityEvent::TWO_FACTOR_FAILED, $user, $user, ['method' => 'totp', 'guard' => 'sanctum']);

            throw ValidationException::withMessages([
                'code' => ['The provided two-factor code is invalid.'],
            ]);
        }

        $verifier->clearFailures($user);
    }

    /**
     * Handle API logout request.
     *
     * @param  Request  $request  The incoming HTTP request
     */
    public function logout(Request $request): JsonResponse
    {
        // Revoke the current access token
        $request->user()->currentAccessToken()->delete();

        return response()->json([
            'message' => 'Logged out successfully',
        ]);
    }

    /**
     * Get the authenticated user.
     *
     * @param  Request  $request  The incoming HTTP request
     */
    public function user(Request $request): JsonResponse
    {
        $user = $request->user();

        return response()->json([
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'role' => $user->role,
            'organization_id' => $user->organization_id,
            'organization' => $user->organization ? [
                'id' => $user->organization->id,
                'name' => $user->organization->name,
            ] : null,
            // Every organization the user belongs to; a token works in one
            // (organization above): sign in with organization_id for another.
            'organizations' => app(OrganizationMembershipService::class)->organizationsFor($user)
                ->map(fn ($organization) => ['id' => (int) $organization->id, 'name' => $organization->name])
                ->values(),
            'permissions' => $user->getAllPermissions(),
        ]);
    }

    /**
     * Create a new API token.
     *
     * @param  Request  $request  The incoming HTTP request containing token name and abilities
     */
    public function createToken(Request $request): JsonResponse
    {
        $user = $request->user();
        $isAdmin = $user->isAdmin();

        // Allowlist of valid token abilities: every Permission enum case and
        // every permission an active plugin registered, plus the wildcard '*'
        // which only admins may request.
        $allowedAbilities = Permission::values();
        $allowedAbilities[] = '*';

        $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'abilities' => ['nullable', 'array'],
            'abilities.*' => ['string', Rule::in($allowedAbilities)],
            'expires_in_days' => ['nullable', 'integer', Rule::in(PersonalAccessToken::EXPIRY_DAYS)],
        ]);

        // A minted token is never broader than the token minting it, nor than
        // the user's own permissions. What the caller may grant:
        //   - unrestricted caller (session, login `*` token): admin → ['*'],
        //     non-admin → the permissions they hold
        //   - scoped caller token → its declared abilities (for a non-admin,
        //     only those they still hold)
        // Never [] : CheckApiPermission treats a token without declared
        // abilities as unrestricted (kept for tokens minted before this rule).
        $declared = CheckApiPermission::declaredAbilities($user->currentAccessToken());
        $held = $isAdmin ? null : $user->getAllPermissions();

        if ($declared === null) {
            $grantable = $isAdmin ? ['*'] : $held;
        } else {
            $grantable = $isAdmin ? $declared : array_values(array_intersect($declared, $held));
        }

        if ($request->filled('abilities')) {
            $abilities = array_values(array_unique($request->input('abilities')));

            if (in_array('*', $abilities, true) && $grantable !== ['*']) {
                throw ValidationException::withMessages([
                    'abilities' => [$isAdmin
                        ? 'A scoped token cannot issue wildcard (*) tokens.'
                        : 'Only admin users may issue wildcard (*) tokens.'],
                ]);
            }

            if ($grantable !== ['*'] && array_diff($abilities, $grantable) !== []) {
                throw ValidationException::withMessages([
                    'abilities' => ['You can only grant abilities your current token and permissions allow: '
                        .implode(', ', array_diff($abilities, $grantable)).' is not allowed.'],
                ]);
            }
        } else {
            $abilities = $grantable;
        }

        if ($abilities === []) {
            throw ValidationException::withMessages([
                'abilities' => ['You hold no permissions that could be granted to a token.'],
            ]);
        }

        // The minted token remembers the token that minted it (never a value
        // from the request), so revoking that token revokes this one too.
        // A session caller (the browser) has no token, so no parent.
        $caller = $user->currentAccessToken();
        $parentId = $caller instanceof PersonalAccessToken && $caller->exists ? (int) $caller->getKey() : null;

        $token = DB::transaction(function () use ($user, $request, $abilities, $parentId) {
            $token = $user->createToken($request->name, $abilities, $this->mintedTokenExpiry($request));

            if ($parentId !== null) {
                $token->accessToken->forceFill(['parent_token_id' => $parentId])->save();
            }

            return $token;
        });

        return response()->json([
            'message' => 'Token created successfully',
            'token' => $token->plainTextToken,
            'name' => $request->name,
            'abilities' => $abilities,
            'expires_at' => $token->accessToken->expires_at?->toIso8601String(),
        ], 201);
    }

    /**
     * When a token minted through the API expires: after the days asked for
     * (default 90), but never later than the token minting it, so a leaked
     * token cannot be traded for one that outlives it.
     */
    private function mintedTokenExpiry(Request $request): \DateTimeInterface
    {
        // Missing, null and "" all mean the default; validation already
        // refused anything outside the allowlist.
        $days = $request->filled('expires_in_days')
            ? (int) $request->input('expires_in_days')
            : PersonalAccessToken::DEFAULT_MINTED_EXPIRY_DAYS;
        $expiresAt = now()->addDays($days);

        $caller = $request->user()->currentAccessToken();
        $callerExpiry = $caller instanceof PersonalAccessToken ? $caller->expires_at : null;

        if ($callerExpiry instanceof \DateTimeInterface && $callerExpiry < $expiresAt) {
            return $callerExpiry;
        }

        return $expiresAt;
    }

    /**
     * Revoke a specific token.
     *
     * @param  Request  $request  The incoming HTTP request
     * @param  int  $tokenId  The ID of the token to revoke
     */
    public function revokeToken(Request $request, int $tokenId): JsonResponse
    {
        // Only tokens of the organization this token works in.
        $token = $request->user()->organizationTokens()->find($tokenId);

        if (! $token) {
            return response()->json([
                'message' => 'Token not found',
                'error' => 'not_found',
            ], 404);
        }

        $token->delete();

        return response()->json([
            'message' => 'Token revoked successfully',
        ]);
    }
}
