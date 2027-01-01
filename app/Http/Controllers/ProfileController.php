<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Domains\Organizations\Models\User;
use App\Domains\Organizations\Rules\CurrentPassword;
use App\Domains\Organizations\Services\KnownSignInDevice;
use App\Domains\Organizations\Services\OrganizationMembershipService;
use App\Http\Requests\ProfileUpdateRequest;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redirect;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Controller for managing user profile.
 *
 * Handles displaying, updating, and deleting the authenticated
 * user's profile information.
 */
class ProfileController extends Controller
{
    /**
     * Display the user's profile form.
     *
     * @param  Request  $request  The incoming HTTP request
     */
    public function edit(Request $request): Response
    {
        return Inertia::render('Profile/Edit', [
            'mustVerifyEmail' => $request->user() instanceof MustVerifyEmail,
            'status' => session('status'),
        ]);
    }

    /**
     * Update the user's profile information.
     *
     * @param  ProfileUpdateRequest  $request  The validated profile update request
     */
    public function update(ProfileUpdateRequest $request): RedirectResponse
    {
        // The email is written only when it actually changes.
        $request->user()->fill($request->safe()->only($request->changesEmail() ? ['name', 'email'] : ['name']));

        $emailChanged = $request->user()->isDirty('email');
        if ($emailChanged) {
            $request->user()->email_verified_at = null;
        }

        $request->user()->save();

        if ($emailChanged) {
            // The known-browser entry is filed under the email: file this
            // browser again under the new one.
            app(KnownSignInDevice::class)->markKnown($request->user()->fresh(), $request);
        }

        return Redirect::route('profile.edit');
    }

    /**
     * Delete the user's account.
     *
     * @param  Request  $request  The incoming HTTP request with password confirmation
     */
    public function destroy(Request $request): RedirectResponse
    {
        $request->validate([
            'password' => ['required', new CurrentPassword($request->user())],
        ]);

        $user = $request->user();

        // Like deleting a user from the Users screen, never leave an
        // organization (home or joined) without an administrator. Checked
        // and deleted under those organizations' lock, so two administrators
        // deleting their accounts at once cannot both pass.
        $deleted = DB::transaction(function () use ($user): bool {
            $memberships = app(OrganizationMembershipService::class);
            $memberships->lockAdministrators(...$memberships->administeredOrganizationIds($user));

            if ($this->isLastAdministratorAnywhere($user)) {
                return false;
            }

            Auth::logout();

            $user->delete();

            return true;
        });

        if (! $deleted) {
            return Redirect::back()->withErrors([
                'password' => __('Cannot delete the last administrator.'),
            ]);
        }

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return Redirect::to('/');
    }

    /**
     * Whether $user is the only administrator of their home organization or
     * of any other organization they belong to.
     */
    private function isLastAdministratorAnywhere(User $user): bool
    {
        $memberships = app(OrganizationMembershipService::class);

        foreach ($memberships->administeredOrganizationIds($user) as $organizationId) {
            if ($memberships->isLastAdministrator($organizationId, $user)) {
                return true;
            }
        }

        return false;
    }
}
