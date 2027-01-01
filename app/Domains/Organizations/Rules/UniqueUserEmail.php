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

        $address = mb_strtolower(trim($value));

        // Keeping your own address, in any capitals, is not a change (it is
        // not written), so an account that already shares its address with
        // another in other capitals can still be saved.
        if ($this->ignoreUserId !== null) {
            $current = User::query()->whereKey($this->ignoreUserId)->value('email');

            if (is_string($current) && mb_strtolower($current) === $address) {
                return;
            }
        }

        $taken = User::query()
            ->whereRaw('LOWER(email) = ?', [$address])
            ->when($this->ignoreUserId !== null, fn ($query) => $query->whereKeyNot($this->ignoreUserId))
            ->exists();

        if ($taken) {
            $fail('validation.unique')->translate();
        }
    }
}
