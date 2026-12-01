<?php

declare(strict_types=1);

namespace App\Mcp\Concerns;

use App\Domains\Organizations\Models\User;
use App\Domains\Stock\Services\WarehouseAccessService;
use App\Http\Middleware\CheckApiPermission;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Support\Facades\Auth;

trait AuthenticatesMcpRequest
{
    protected function user(): User
    {
        $user = Auth::guard('sanctum')->user() ?? request()?->user();

        if (! $user instanceof User) {
            throw new AuthenticationException('MCP requests require an authenticated Sanctum token.');
        }

        return $user;
    }

    protected function organizationId(): int
    {
        $orgId = $this->user()->organization_id;

        if ($orgId === null) {
            throw new AuthorizationException('Authenticated user is not attached to an organization.');
        }

        return (int) $orgId;
    }

    /**
     * Warehouse-level access for the acting user (same rule as web/REST).
     */
    protected function warehouseAccess(): WarehouseAccessService
    {
        return app(WarehouseAccessService::class);
    }

    /**
     * @param  array<int, string>  $permissions  Any of these grants access.
     */
    protected function authorize(array $permissions): void
    {
        if (! $this->allows(...$permissions)) {
            throw new AuthorizationException(
                'Token lacks any of the required permissions: '.implode(', ', $permissions)
            );
        }
    }

    /**
     * Whether the acting user AND token hold any of these permissions.
     *
     * The acting token's declared abilities are enforced as well as the
     * user's role permissions, so a scoped ("read-only") token can't drive a
     * destructive MCP tool. Unrestricted for session tokens, no declared
     * scope, or a `*` token (see CheckApiPermission::tokenAllows).
     */
    protected function allows(string ...$permissions): bool
    {
        $user = $this->user();
        $tokenAllows = CheckApiPermission::tokenAllows($user->currentAccessToken());

        foreach ($permissions as $permission) {
            if ($user->hasPermission($permission) && $tokenAllows($permission)) {
                return true;
            }
        }

        return false;
    }
}
