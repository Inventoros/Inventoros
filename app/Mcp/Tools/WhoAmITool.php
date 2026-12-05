<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Domains\Organizations\Enums\Permission;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Services\OrganizationMembershipService;
use App\Http\Middleware\CheckApiPermission;
use Illuminate\Auth\AuthenticationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class WhoAmITool extends McpTool
{
    protected string $name = 'who_am_i';

    protected string $description = 'Identify the authenticated user, their role in the token organization, the active organizations they belong to, and the permissions this token holds. Run this first to confirm the token is wired up correctly and to see which tools it may use.';

    public function handle(Request $request): Response
    {
        try {
            $user = $this->user();
        } catch (AuthenticationException $e) {
            return Response::error($e->getMessage());
        }

        $token = $user->currentAccessToken();
        $tokenAllows = CheckApiPermission::tokenAllows($token);

        // What this token can actually do: the user's role permissions that
        // the token's declared abilities also allow (the rule every tool
        // checks), so an agent can see its scope before acting.
        $permissions = array_values(array_filter(
            Permission::values(),
            fn (string $permission): bool => $user->hasPermission($permission) && $tokenAllows($permission),
        ));

        return $this->json([
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'role' => $user->role,
            ],
            'organization_id' => $user->organization_id,
            'organizations' => app(OrganizationMembershipService::class)->organizationsFor($user)
                ->map(fn (Organization $organization) => [
                    'id' => $organization->id,
                    'name' => $this->untrusted($organization->name),
                    'is_home' => $organization->id === $user->homeOrganizationId(),
                ])->values()->all(),
            'is_admin' => (bool) $user->is_admin,
            'is_manager' => (bool) $user->is_manager,
            'token_scoped' => CheckApiPermission::declaredAbilities($token) !== null,
            'permissions' => $permissions,
        ]);
    }
}
