<?php

declare(strict_types=1);

namespace App\Http\Requests\Auth;

use App\Domains\Organizations\Models\User;
use App\Domains\Organizations\Services\AccountLoginLimiter;
use App\Domains\Organizations\Services\KnownSignInDevice;
use Illuminate\Auth\Events\Lockout;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Form request for handling user authentication.
 *
 * Validates credentials and manages rate limiting for login attempts: per
 * email and client address, and per account whatever the address (see
 * AccountLoginLimiter).
 */
final class LoginRequest extends FormRequest
{
    public const MAX_LOGIN_ATTEMPTS = 5;

    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'email' => ['required', 'string', 'email'],
            'password' => ['required', 'string'],
        ];
    }

    /**
     * Attempt to authenticate the request's credentials.
     *
     * @throws ValidationException
     */
    public function authenticate(): void
    {
        $this->countAttemptWithinLimits();

        // The address as stored, so the sign-in ignores the capitals typed.
        $email = User::findForSignIn($this->string('email')->value())?->email ?? $this->string('email')->value();

        if (! Auth::attempt(['email' => $email, 'password' => $this->input('password')], $this->boolean('remember'))) {
            throw ValidationException::withMessages([
                'email' => trans('auth.failed'),
            ]);
        }

        RateLimiter::clear($this->throttleKey());
        app(AccountLoginLimiter::class)->clear($this->string('email')->value());

        // This browser now knows the password, so the account's failed
        // sign-in budget no longer applies to it (see KnownSignInDevice).
        $user = Auth::user();
        if ($user instanceof User) {
            Cookie::queue(app(KnownSignInDevice::class)->cookieFor($user, $this));
        }
    }

    /**
     * Count this attempt against both limits, then ensure it is within them.
     *
     * Counted before the password is checked, so requests sent in parallel
     * cannot all pass the check before the first failure is recorded. A
     * successful sign-in clears both counts (see authenticate()).
     *
     * @throws ValidationException
     */
    private function countAttemptWithinLimits(): void
    {
        $account = app(AccountLoginLimiter::class);
        $device = app(KnownSignInDevice::class);
        $email = $this->string('email')->value();

        if (RateLimiter::hit($this->throttleKey()) > self::MAX_LOGIN_ATTEMPTS) {
            $seconds = RateLimiter::availableIn($this->throttleKey());

            // When the account is held as well, give the longer wait, so
            // nobody retries after a minute only to be told an hour.
            if ($account->isSpent($email) && ! $device->recognises($this, $email)) {
                $seconds = max($seconds, $account->secondsUntilAvailable($email));
            }
        } elseif (! $account->countAttempt($email) && ! $device->recognises($this, $email)) {
            // A browser that signed in to this account before is exempt, so
            // someone spending the budget cannot keep the owner out.
            $seconds = $account->secondsUntilAvailable($email);
        } else {
            return;
        }

        event(new Lockout($this));

        throw ValidationException::withMessages([
            'email' => AccountLoginLimiter::lockoutMessage($seconds),
        ]);
    }

    /**
     * Get the rate limiting throttle key for the request. The address is
     * hashed so the key fits the database cache's varchar(255) key column
     * however long the submitted address is.
     */
    public function throttleKey(): string
    {
        return 'login|'.sha1(Str::transliterate(Str::lower($this->string('email')))).'|'.$this->ip();
    }
}
