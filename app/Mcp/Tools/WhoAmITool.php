<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Mcp\Concerns\AuthenticatesMcpRequest;
use App\Models\Auth\Organization;
use App\Services\Organizations\OrganizationMembershipService;
use Illuminate\Auth\AuthenticationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class WhoAmITool extends Tool
{
    use AuthenticatesMcpRequest;

    protected string $name = 'who_am_i';

    protected string $description = 'Identify the authenticated user, their role in the token organization, and the active organizations they belong to.';

    public function handle(Request $request): Response
    {
        try {
            $user = $this->user();
        } catch (AuthenticationException $e) {
            return Response::error($e->getMessage());
        }

        return Response::json([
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
                    'name' => $organization->name,
                    'is_home' => $organization->id === $user->homeOrganizationId(),
                ]),
            'is_admin' => (bool) $user->is_admin,
            'is_manager' => (bool) $user->is_manager,
        ]);
    }
}
