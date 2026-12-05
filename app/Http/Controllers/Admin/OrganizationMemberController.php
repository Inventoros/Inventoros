<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Domains\Organizations\Models\OrganizationInvitation;
use App\Domains\Organizations\Models\Role;
use App\Domains\Organizations\Services\MemberManagementService;
use App\Domains\Organizations\Services\OrganizationMembershipService;
use App\Domains\Organizations\Support\RoleAssignmentGuard;
use App\Domains\Stock\Services\WarehouseAccessService;
use App\Http\Controllers\Controller;
use App\Http\Requests\Organizations\StoreMemberRequest;
use App\Http\Requests\Organizations\UpdateMemberRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

final class OrganizationMemberController extends Controller
{
    public function __construct(private readonly MemberManagementService $members) {}

    public function index(Request $request, WarehouseAccessService $warehouses): Response
    {
        $actor = $request->user();
        $filters = $request->validate(['search' => ['nullable', 'string', 'max:255']]);
        $admin = $actor->isAdmin();
        $roles = Role::forOrganization($actor->organization_id)->custom()->orderBy('name')->get(['id', 'name', 'slug']);

        return Inertia::render('Admin/Members/Index', [
            'members' => $this->members->list($actor, $filters['search'] ?? null),
            'filters' => ['search' => $filters['search'] ?? null],
            'baseRoles' => $admin ? OrganizationMembershipService::ROLES : ['member'],
            'roles' => $admin ? $roles : $roles->filter(fn (Role $role) => RoleAssignmentGuard::violation([$role->id], $actor) === null)->values(),
            'warehouses' => $warehouses->accessibleWarehousesQuery($actor)->orderBy('name')->get(['id', 'name']),
            'pendingInvitations' => OrganizationInvitation::pending()->where('organization_id', $actor->organization_id)
                ->latest('id')->get(['id', 'email', 'name', 'role', 'created_at', 'expires_at']),
            'pluginComponents' => plugin_slots('organization.members.index', ['header', 'footer', 'member-actions']),
        ]);
    }

    public function addable(Request $request): JsonResponse
    {
        $filters = $request->validate(['search' => ['nullable', 'string', 'max:255']]);

        return response()->json(['users' => $this->members->addable($request->user(), $filters['search'] ?? '')]);
    }

    public function store(StoreMemberRequest $request): RedirectResponse
    {
        $data = $request->validated();
        $this->members->addById($request->user(), (int) $data['user_id'], $data['role'], $data['role_ids'] ?? [], $data['warehouse_ids'] ?? null);

        return to_route('organization.members.index')->with('success', __('Member added.'));
    }

    public function update(UpdateMemberRequest $request): RedirectResponse
    {
        $data = $request->validated();
        $this->members->update($request->user(), $request->member, $data['role'] ?? null, $data['role_ids'], $data['warehouse_ids'] ?? null);

        return to_route('organization.members.index')->with('success', __('Member access updated.'));
    }

    public function destroy(Request $request, int $member, OrganizationMembershipService $memberships): RedirectResponse
    {
        $actor = $request->user();
        $this->members->remove($actor, $memberships->members((int) $actor->organization_id)->findOrFail($member));

        return to_route('organization.members.index')->with('success', __('Member withdrawn.'));
    }
}
