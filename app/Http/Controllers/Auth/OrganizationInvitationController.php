<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use App\Domains\Organizations\Models\OrganizationInvitation;
use App\Domains\Organizations\Services\OrganizationInvitationService;
use App\Http\Controllers\Controller;
use App\Support\ApplicationUrl;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

final class OrganizationInvitationController extends Controller
{
    public function __construct(private readonly OrganizationInvitationService $invitations) {}

    public function show(Request $request, string $token): Response|RedirectResponse
    {
        $invitation = $this->resolve($request, $token);
        $signedUrl = fn (string $route, array $query = []) => ApplicationUrl::temporarySignedRoute(
            $route, $invitation->expires_at, ['token' => $token] + $query,
        );
        $user = $request->user();
        $step = 'choose';
        $action = null;
        if ($user !== null) {
            $step = $invitation->email === Str::lower($user->email) ? 'accept' : 'wrongAccount';
            $action = $step === 'accept' ? $signedUrl('invitations.accept') : null;
        } else {
            $request->session()->put('url.intended', $signedUrl('invitations.show'));
            if ($request->boolean('continue')) {
                if (! $this->invitations->needsAccount($invitation)) {
                    return redirect()->route('login');
                }
                $step = 'register';
                $action = $signedUrl('invitations.register');
            } else {
                $action = $signedUrl('invitations.show', ['continue' => 1]);
            }
        }

        return Inertia::render('Auth/AcceptInvitation', [
            'organization' => $invitation->organization->name,
            'email' => $invitation->email,
            'name' => $invitation->name,
            'step' => $step,
            'action' => $action,
            'declineUrl' => $step === 'accept' ? $signedUrl('account.invitations.decline', ['invitation' => $invitation->id]) : null,
        ]);
    }

    public function register(Request $request, string $token): RedirectResponse
    {
        $invitation = $this->resolve($request, $token);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'password' => ['required', 'confirmed', Password::defaults()],
        ]);
        $user = $this->invitations->acceptAsNew($invitation, $data['name'], $data['password']);
        Auth::login($user);
        $request->session()->regenerate();
        $request->session()->forget('url.intended');

        return $this->accepted();
    }

    public function accept(Request $request, string $token): RedirectResponse
    {
        $this->invitations->acceptAsExisting($this->resolve($request, $token), $request->user());

        return $this->accepted();
    }

    public function acceptInApp(Request $request, int $invitation): RedirectResponse
    {
        $this->invitations->acceptAsExisting($this->forAccount($request, $invitation), $request->user());

        return $this->accepted();
    }

    public function decline(Request $request, int $invitation): RedirectResponse
    {
        $this->invitations->decline($this->forAccount($request, $invitation), $request->user());

        return redirect()->route('dashboard')->with('success', __('Invitation declined.'));
    }

    private function accepted(): RedirectResponse
    {
        return redirect()->route('dashboard')->with('success', __('Invitation accepted.'));
    }

    private function resolve(Request $request, string $token): OrganizationInvitation
    {
        abort_unless($request->hasValidSignature(), 404);

        return $this->invitations->findPending($token) ?? abort(404);
    }

    private function forAccount(Request $request, int $id): OrganizationInvitation
    {
        $user = $request->user();
        $invitation = OrganizationInvitation::pending()->where('email', Str::lower($user->email))->whereKey($id)->firstOrFail();
        // An account can change its email. An unverified address needs the proof of ownership in the emailed link.
        if ($request->has('token') || $request->has('signature')) {
            abort_unless($request->hasValidSignature()
                && hash_equals($invitation->token_hash, hash('sha256', (string) $request->query('token'))), 404);
        } elseif (! $user->hasVerifiedEmail()) {
            throw ValidationException::withMessages(['invitation' => __('Open the invitation in your email to confirm your address.')]);
        }

        return $invitation;
    }
}
