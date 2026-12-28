<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Domains\Platform\Support\PluginAdministration;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Limits installation-wide plugin changes to the plugin administrator
 * organization (see PluginAdministration). Used together with
 * `permission:manage_plugins`.
 *
 * With the `code` parameter (upload, marketplace install and update,
 * activate) the user must also be an administrator.
 */
final class EnsurePluginAdministrator
{
    public const CODE = self::class.':code';

    public function handle(Request $request, Closure $next, ?string $scope = null): Response
    {
        abort_unless(
            PluginAdministration::isAdministratorOrganization($request->user()),
            403,
            'Plugins are shared by every organization on this installation, so only the plugin administrator organization can change them.',
        );

        if ($scope === 'code') {
            abort_unless(
                PluginAdministration::canAddPluginCode($request->user()),
                403,
                __('Uploading, installing, updating or activating a plugin needs an administrator, because plugin code runs for every organization on this installation.'),
            );
        }

        return $next($request);
    }
}
