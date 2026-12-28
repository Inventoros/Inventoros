<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use App\Domains\Organizations\Rules\CurrentPassword;
use App\Domains\Organizations\Services\KnownSignInDevice;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules\Password;

/**
 * Controller for password updates.
 *
 * Handles updating the authenticated user's password.
 */
class PasswordController extends Controller
{
    /**
     * Update the user's password.
     *
     * @param  Request  $request  The incoming HTTP request containing password data
     */
    public function update(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'current_password' => ['required', new CurrentPassword($request->user())],
            'password' => ['required', Password::defaults(), 'confirmed'],
        ]);

        $user = $request->user();
        $user->update([
            'password' => Hash::make($validated['password']),
        ]);

        // This browser stays known for the per-account sign-in limit; the
        // entries other browsers hold were for the old password.
        app(KnownSignInDevice::class)->markKnown($user, $request);

        return back();
    }
}
