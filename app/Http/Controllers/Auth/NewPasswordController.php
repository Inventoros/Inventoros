<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use App\Domains\Organizations\Models\PersonalAccessToken;
use App\Domains\Organizations\Models\User;
use App\Domains\Organizations\Services\AccountLoginLimiter;
use App\Http\Controllers\Controller;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Controller for password reset.
 *
 * Handles displaying the reset password form and resetting
 * user passwords via email token.
 */
class NewPasswordController extends Controller
{
    /**
     * Display the password reset view.
     *
     * @param  Request  $request  The incoming HTTP request
     */
    public function create(Request $request): Response
    {
        return Inertia::render('Auth/ResetPassword', [
            'email' => $request->email,
            'token' => $request->route('token'),
        ]);
    }

    /**
     * Handle an incoming new password request.
     *
     * @param  Request  $request  The incoming HTTP request containing new password data
     *
     * @throws ValidationException
     */
    public function store(Request $request): RedirectResponse
    {
        $request->validate([
            'token' => 'required',
            'email' => 'required|email',
            'password' => ['required', 'confirmed', Rules\Password::defaults()],
        ]);

        // Here we will attempt to reset the user's password. If it is successful we
        // will update the password on an actual user model and persist it to the
        // database. Otherwise we will parse the error and return the response.
        // The address as stored, so the reset works whatever capitals were typed.
        $email = (string) $request->input('email');
        $status = Password::reset(
            ['email' => User::findForSignIn($email)?->email ?? $email] + $request->only('password', 'password_confirmation', 'token'),
            function ($user) use ($request) {
                $user->forceFill([
                    'password' => Hash::make($request->password),
                    'remember_token' => Str::random(60),
                ])->save();

                // Account recovery also evicts API tokens: a new password
                // already ends other browser sessions, and a leaked token
                // must not outlive the recovery. One delete per token so
                // each revocation reaches the security log, minted tokens
                // before the token that minted them.
                PersonalAccessToken::revokeWithMinted($user->tokens()->pluck('id')->all());

                // A completed reset proves control of the mailbox, so the
                // owner is never kept out by someone spending the account's
                // failed sign-in budget.
                app(AccountLoginLimiter::class)->clear($user->email);

                event(new PasswordReset($user));
            }
        );

        // If the password was successfully reset, we will redirect the user back to
        // the application's home authenticated view. If there is an error we can
        // redirect them back to where they came from with their error message.
        if ($status == Password::PASSWORD_RESET) {
            return redirect()->route('login')->with('status', __($status));
        }

        throw ValidationException::withMessages([
            'email' => [trans($status)],
        ]);
    }
}
