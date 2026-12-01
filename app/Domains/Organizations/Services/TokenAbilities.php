<?php

declare(strict_types=1);

namespace App\Domains\Organizations\Services;

use App\Domains\Organizations\Enums\Permission;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * What the acting API token is restricted to, on top of its user's role.
 */
final class TokenAbilities
{
    /**
     * Build a predicate for whether the acting token grants a given ability.
     *
     * A token is unrestricted (the predicate always returns true) when it is
     * not a personal access token (session/TransientToken), declares no
     * abilities, or declares the `*` wildcard. Only a token that declares a
     * specific ability set restricts to it.
     *
     * @return callable(string): bool
     */
    public static function tokenAllows(mixed $token): callable
    {
        $abilities = self::declaredAbilities($token);

        if ($abilities === null) {
            return fn (string $p): bool => true;
        }

        return fn (string $p): bool => in_array($p, $abilities, true);
    }

    /**
     * Whether the acting token carries the user's full authority: it is
     * unrestricted (see declaredAbilities()) or it declares every known
     * permission. Settings > API tokens offers no `*` option, so "select
     * all" produces the full list; that token is a full-access token.
     */
    public static function grantsFullAccess(mixed $token): bool
    {
        $abilities = self::declaredAbilities($token);

        return $abilities === null || array_diff(Permission::values(), $abilities) === [];
    }

    /**
     * The specific abilities the acting token is restricted to, or null when
     * it is unrestricted (see tokenAllows()).
     *
     * @return array<int, string>|null
     */
    public static function declaredAbilities(mixed $token): ?array
    {
        $abilities = $token instanceof PersonalAccessToken ? $token->abilities : null;

        if (! is_array($abilities) || $abilities === [] || in_array('*', $abilities, true)) {
            return null;
        }

        return array_values($abilities);
    }
}
