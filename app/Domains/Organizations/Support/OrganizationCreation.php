<?php

declare(strict_types=1);

namespace App\Domains\Organizations\Support;

use App\Domains\Organizations\Models\User;
use App\Domains\Platform\Support\PluginAdministration;
use Laravel\Sanctum\PersonalAccessToken;

final class OrganizationCreation
{
    public static function mode(): string
    {
        $mode = config('organizations.creation');

        return in_array($mode, ['administrators', 'off'], true) ? $mode : 'installation';
    }

    /** The session user must hold the base admin role in the active organization. */
    public static function allows(?User $user): bool
    {
        $mode = self::mode();

        return $mode !== 'off'
            && $user !== null
            && $user->organization_id !== null
            && ! ($user->currentAccessToken() instanceof PersonalAccessToken)
            && $user->is_admin
            && $user->hasPermission('manage_organization')
            && ($mode === 'administrators' || PluginAdministration::isAdministratorOrganization($user));
    }
}
