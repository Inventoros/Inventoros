<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use App\Domains\Organizations\Services\PasswordReconfirmation;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Controller for password confirmation.
 *
 * Handles displaying and processing password confirmation
 * for sensitive actions.
 */
class ConfirmablePasswordController extends Controller
{
    /**
     * Show the confirm password view.
     */
    public function show(): Response
    {
        return Inertia::render('Auth/ConfirmPassword');
    }

    /**
     * Confirm the user's password.
     *
     * @param  Request  $request  The incoming HTTP request containing password
     *
     * @throws ValidationException
     */
    public function store(Request $request, PasswordReconfirmation $reconfirmation): RedirectResponse
    {
        $reconfirmation->verify($request->user(), $request->input('password'), 'password', __('auth.password'));

        $request->session()->put('auth.password_confirmed_at', time());

        return redirect()->intended(route('dashboard', absolute: false));
    }
}
