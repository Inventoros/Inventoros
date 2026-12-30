<?php

declare(strict_types=1);

namespace App\Domains\Organizations\Support;

use App\Domains\Organizations\Enums\Permission;
use App\Domains\Organizations\Models\User;
use App\Domains\Organizations\Services\TokenAbilities;

/**
 * Whether the acting user may see a colleague's account details (email)
 * where a colleague is named on another record: a warehouse's assigned
 * users, the user who made a stock adjustment.
 *
 * Same gate as a `view_users` route: the user must hold the permission AND
 * the acting token's declared abilities must allow it. Session requests are
 * governed by the user's permissions alone. Without it, colleagues are
 * named only.
 */
final class UserVisibility
{
    public static function allows(?User $user): bool
    {
        if (! $user instanceof User || ! $user->hasPermission(Permission::VIEW_USERS)) {
            return false;
        }

        return TokenAbilities::tokenAllows($user->currentAccessToken())(Permission::VIEW_USERS->value);
    }

    /**
     * The colleague columns to load for the acting user: id and name, plus
     * the email when they may see account details.
     *
     * @return array<int, string>
     */
    public static function columns(?User $user, string $table = 'users'): array
    {
        $columns = ['id', 'name', ...(self::allows($user) ? ['email'] : [])];

        return array_map(fn (string $column) => "{$table}.{$column}", $columns);
    }
}
