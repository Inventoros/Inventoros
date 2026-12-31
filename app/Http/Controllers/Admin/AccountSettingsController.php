<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Rules\CurrentPassword;
use App\Domains\Organizations\Rules\UniqueUserEmail;
use App\Domains\Organizations\Services\KnownSignInDevice;
use App\Domains\Organizations\Services\OrganizationMembershipService;
use App\Http\Controllers\Controller;
use App\Http\Middleware\SetLocale;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Controller for managing user account settings.
 *
 * Handles profile updates, password changes, notification
 * preferences, and user preferences.
 */
class AccountSettingsController extends Controller
{
    /**
     * Display the account settings page.
     *
     * @param  Request  $request  The incoming HTTP request
     */
    public function index(Request $request, OrganizationMembershipService $memberships): Response
    {
        $user = $request->user();
        $roles = $memberships->allMemberships($user);

        return Inertia::render('Settings/Account/Index', [
            'user' => $user,
            'organizations' => $memberships->organizationsFor($user)->map(function (Organization $organization) use ($user, $roles) {
                $home = $organization->id === $user->homeOrganizationId();

                return [
                    'id' => $organization->id,
                    'name' => $organization->name,
                    'role' => $home ? $user->homeRole() : $roles[$organization->id] ?? null,
                    'home' => $home,
                ];
            }),
        ]);
    }

    public function leaveOrganization(Request $request, int $organization, OrganizationMembershipService $memberships): RedirectResponse
    {
        $user = $request->user();
        $org = DB::transaction(function () use ($organization, $user, $memberships) {
            // Take the same organization lock as member management before checking the last administrator.
            $org = $memberships->organizationsForQuery($user)->lockForUpdate()->findOrFail($organization);
            $memberships->remove($org, $user, $user);

            return $org;
        });

        return to_route('settings.account.index', ['tab' => 'organizations'])
            ->with('success', __('You left :organization.', ['organization' => $org->name]));
    }

    /**
     * Update user profile information.
     *
     * @param  Request  $request  The incoming HTTP request containing profile data
     */
    public function updateProfile(Request $request): RedirectResponse
    {
        $user = $request->user();

        // Only a real change of address (ignoring case) is normalised and
        // written. An untouched address stays exactly as stored, even with
        // capitals, because sign-in matches the stored address.
        $submitted = $request->input('email');
        $changesEmail = ! is_string($submitted)
            || mb_strtolower(trim($submitted)) !== mb_strtolower((string) $user->email);

        // New addresses are stored lowercase, as on the profile page.
        if ($changesEmail && is_string($submitted)) {
            $request->merge(['email' => mb_strtolower(trim($submitted))]);
        }

        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'email' => ['required', 'email', 'max:255', new UniqueUserEmail($user->id)],
            // Changing the sign-in email needs the current password.
            'current_password' => $changesEmail ? ['required', 'string', new CurrentPassword($user)] : ['exclude'],
        ]);

        $user->name = $validated['name'];

        if ($changesEmail) {
            $user->email = $validated['email'];
            // A new address is unverified until its owner confirms it.
            $user->email_verified_at = null;
        }

        $user->save();

        if ($changesEmail) {
            // The known-browser entry is filed under the email: file this
            // browser again under the new one.
            app(KnownSignInDevice::class)->markKnown($user->fresh(), $request);
        }

        return redirect()->back()->with('success', __('Profile updated successfully.'));
    }

    /**
     * Update user password.
     *
     * @param  Request  $request  The incoming HTTP request containing password data
     */
    public function updatePassword(Request $request): RedirectResponse
    {
        $user = $request->user();

        $validated = $request->validate([
            'current_password' => ['required', 'string', new CurrentPassword($user, __('auth.password'))],
            'password' => ['required', 'string', 'confirmed', Password::defaults()],
        ]);

        $user->update([
            'password' => Hash::make($validated['password']),
        ]);

        // This browser stays known for the per-account sign-in limit; the
        // entries other browsers hold were for the old password.
        app(KnownSignInDevice::class)->markKnown($user, $request);

        return redirect()->back()->with('success', __('Password updated successfully.'));
    }

    /**
     * Update notification preferences.
     *
     * @param  Request  $request  The incoming HTTP request containing notification preferences
     */
    public function updateNotifications(Request $request): RedirectResponse
    {
        $user = $request->user();

        $validated = $request->validate([
            'email_notifications' => 'boolean',
            'low_stock_alerts' => 'boolean',
            'order_notifications' => 'boolean',
            'system_notifications' => 'boolean',
            'user_activity_alerts' => 'boolean',
            // Per-type email choices from the email settings page.
            'email_low_stock' => 'boolean',
            'email_orders' => 'boolean',
            'email_approvals' => 'boolean',
        ]);

        // Store notification preferences
        $preferences = $user->notification_preferences ?? [];
        $user->notification_preferences = array_merge($preferences, $validated);
        $user->save();

        return redirect()->back()->with('success', __('Notification preferences updated successfully.'));
    }

    /**
     * Update user preferences.
     *
     * @param  Request  $request  The incoming HTTP request containing user preferences
     */
    public function updatePreferences(Request $request): RedirectResponse
    {
        $user = $request->user();

        $validated = $request->validate([
            'theme' => 'nullable|in:light,dark,auto',
            'language' => ['nullable', 'string', Rule::in(SetLocale::SUPPORTED_LOCALES)],
            'items_per_page' => 'nullable|integer|min:10|max:100',
        ]);

        // Store user preferences nested within notification_preferences
        $preferences = $user->notification_preferences ?? [];
        $user->notification_preferences = array_merge($preferences, ['preferences' => $validated]);
        $user->save();

        return redirect()->back()->with('success', __('Preferences updated successfully.'));
    }

    /**
     * Save the language picked in the top-strip language switcher.
     *
     * Only the language changes; the user's other preferences are kept.
     *
     * @param  Request  $request  The incoming HTTP request containing the locale
     */
    public function updateLocale(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'locale' => ['required', 'string', Rule::in(SetLocale::SUPPORTED_LOCALES)],
        ]);

        $user = $request->user();
        $preferences = $user->notification_preferences ?? [];
        $preferences['preferences'] = array_merge($preferences['preferences'] ?? [], ['language' => $validated['locale']]);
        $user->notification_preferences = $preferences;
        $user->save();

        return redirect()->back();
    }
}
