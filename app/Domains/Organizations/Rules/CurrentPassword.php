<?php

declare(strict_types=1);

namespace App\Domains\Organizations\Rules;

use App\Domains\Organizations\Models\User;
use App\Domains\Organizations\Services\PasswordReconfirmation;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * The value is $user's current password. Use instead of Laravel's
 * `current_password` rule: wrong passwords count against the account's
 * re-check budget and are recorded (see PasswordReconfirmation).
 */
final class CurrentPassword implements ValidationRule
{
    public function __construct(
        private readonly User $user,
        private readonly ?string $wrongPasswordMessage = null,
    ) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $error = app(PasswordReconfirmation::class)->check($this->user, $value, $this->wrongPasswordMessage);

        if ($error !== null) {
            $fail($error);
        }
    }
}
