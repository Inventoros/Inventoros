<?php

declare(strict_types=1);

namespace App\Domains\Organizations\Rules;

use App\Domains\Organizations\Models\User;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * No other account uses this email address, whatever its capitals.
 *
 * Sign-in, invitations and the user import treat addresses case-insensitively,
 * but SQLite and PostgreSQL compare text case-sensitively, so Laravel's plain
 * `unique` rule let a second account register "pat@example.com" next to an
 * existing "Pat@Example.com".
 */
final class UniqueUserEmail implements ValidationRule
{
    public function __construct(private readonly ?int $ignoreUserId = null) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value)) {
            return;
        }

        $taken = User::query()
            ->whereRaw('LOWER(email) = ?', [mb_strtolower(trim($value))])
            ->when($this->ignoreUserId !== null, fn ($query) => $query->whereKeyNot($this->ignoreUserId))
            ->exists();

        if ($taken) {
            $fail('validation.unique')->translate();
        }
    }
}
