<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Domains\Organizations\Models\PermissionSet;
use App\Domains\Organizations\Models\User;
use App\Http\Controllers\Api\Concerns\HandlesApiResponses;
use App\Http\Controllers\Controller;
use App\Http\Middleware\CheckApiPermission;
use App\Http\Requests\Api\PermissionSet\StorePermissionSetRequest;
use App\Http\Requests\Api\PermissionSet\UpdatePermissionSetRequest;
use Dedoc\Scramble\Attributes\QueryParameter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * @tags Permission Sets
 */
class PermissionSetController extends Controller
{
    use HandlesApiResponses;

    /**
     * List permission sets.
     */
    #[QueryParameter('category', description: 'Filter by category (inventory, orders, purchasing, admin, reports)', type: 'string')]
    #[QueryParameter('templates_only', description: 'Show only template permission sets', type: 'boolean')]
    public function index(Request $request): JsonResponse
    {
        $organizationId = $request->user()->organization_id;

        $sets = PermissionSet::forOrganization($organizationId)
            ->active()
            ->when($this->filter($request, 'category'), function ($query, $category) {
                $query->inCategory($category);
            })
            ->when($request->input('templates_only'), function ($query) {
                $query->templates();
            })
            ->orderBy('position')
            ->get();

        return response()->json([
            'data' => $sets->map(function ($set) {
                return [
                    'id' => $set->id,
                    'name' => $set->name,
                    'slug' => $set->slug,
                    'description' => $set->description,
                    'category' => $set->category,
                    'icon' => $set->icon,
                    'permissions' => $set->permissions,
                    'permission_count' => $set->permission_count,
                    'is_template' => $set->is_template,
                    'is_active' => $set->is_active,
                ];
            }),
        ]);
    }

    /**
     * Store a newly created permission set.
     *
     * @param  Request  $request  The incoming HTTP request containing permission set data
     */
    public function store(StorePermissionSetRequest $request): JsonResponse
    {
        $validated = $request->validated();

        if ($denied = $this->permissionsExceedingActor($request->user(), $validated['permissions'] ?? [])) {
            return $denied;
        }

        $validated['organization_id'] = $request->user()->organization_id;
        $validated['is_template'] = false;

        $set = PermissionSet::create($validated);

        return response()->json([
            'message' => __('Permission set created successfully'),
            'data' => [
                'id' => $set->id,
                'name' => $set->name,
                'slug' => $set->slug,
                'description' => $set->description,
                'category' => $set->category,
                'permissions' => $set->permissions,
                'permission_count' => $set->permission_count,
            ],
        ], 201);
    }

    /**
     * Display the specified permission set.
     *
     * @param  Request  $request  The incoming HTTP request
     * @param  PermissionSet  $permissionSet  The permission set to display
     */
    public function show(Request $request, PermissionSet $permissionSet): JsonResponse
    {
        // Ensure user can view this set
        if (! $permissionSet->is_template &&
            $permissionSet->organization_id !== $request->user()->organization_id) {
            return response()->json(['message' => __('Permission set not found')], 404);
        }

        return response()->json([
            'data' => [
                'id' => $permissionSet->id,
                'name' => $permissionSet->name,
                'slug' => $permissionSet->slug,
                'description' => $permissionSet->description,
                'category' => $permissionSet->category,
                'icon' => $permissionSet->icon,
                'permissions' => $permissionSet->permissions,
                'permission_count' => $permissionSet->permission_count,
                'is_template' => $permissionSet->is_template,
                'is_active' => $permissionSet->is_active,
                'roles_count' => $permissionSet->roles()->count(),
            ],
        ]);
    }

    /**
     * Update the specified permission set.
     *
     * @param  Request  $request  The incoming HTTP request containing updated permission set data
     * @param  PermissionSet  $permissionSet  The permission set to update
     */
    public function update(UpdatePermissionSetRequest $request, PermissionSet $permissionSet): JsonResponse
    {
        // Cannot edit templates or sets from other organizations
        if ($permissionSet->is_template ||
            $permissionSet->organization_id !== $request->user()->organization_id) {
            return response()->json(['message' => __('Cannot modify this permission set')], 403);
        }

        $validated = $request->validated();

        // A set only confers its permissions while active, so switching one
        // back on grants its stored permissions just as writing them would.
        $activating = ($validated['is_active'] ?? false) && ! $permissionSet->is_active;
        $requested = $validated['permissions'] ?? ($activating ? $permissionSet->permissions ?? [] : []);

        if ($denied = $this->permissionsExceedingActor($request->user(), $requested)) {
            return $denied;
        }

        $permissionSet->update($validated);

        return response()->json([
            'message' => __('Permission set updated successfully'),
            'data' => [
                'id' => $permissionSet->id,
                'name' => $permissionSet->name,
                'slug' => $permissionSet->slug,
                'description' => $permissionSet->description,
                'permissions' => $permissionSet->permissions,
                'permission_count' => $permissionSet->permission_count,
            ],
        ]);
    }

    /**
     * Remove the specified permission set.
     *
     * @param  Request  $request  The incoming HTTP request
     * @param  PermissionSet  $permissionSet  The permission set to delete
     */
    public function destroy(Request $request, PermissionSet $permissionSet): JsonResponse
    {
        // Cannot delete templates or sets from other organizations
        if ($permissionSet->is_template ||
            $permissionSet->organization_id !== $request->user()->organization_id) {
            return response()->json(['message' => __('Cannot delete this permission set')], 403);
        }

        // Check if any roles are using this set
        if ($permissionSet->roles()->count() > 0) {
            return response()->json([
                'message' => __('Cannot delete permission set: it is currently assigned to roles'),
            ], 422);
        }

        $permissionSet->delete();

        return response()->json([
            'message' => __('Permission set deleted successfully'),
        ]);
    }

    /**
     * Get available categories.
     */
    public function categories(): JsonResponse
    {
        return response()->json([
            'data' => [
                ['value' => 'inventory', 'label' => 'Inventory'],
                ['value' => 'orders', 'label' => 'Orders'],
                ['value' => 'purchasing', 'label' => 'Purchasing'],
                ['value' => 'admin', 'label' => 'Administration'],
                ['value' => 'reports', 'label' => 'Reports'],
            ],
        ]);
    }

    /**
     * Guard: a non-admin may only build/edit a permission set from permissions
     * they themselves hold, so a delegated permission-set manager can't embed
     * manage_organization / delete_users etc. into a set applied to their own
     * role and escalate (set permissions merge into effective role
     * permissions). Admins are unrestricted unless acting through a scoped
     * token, which limits them to the token's abilities. Returns a 403 response when the
     * request exceeds the actor's own permissions, or null when allowed.
     */
    private function permissionsExceedingActor(User $actor, array $requested): ?JsonResponse
    {
        // An administrator acting through a token scoped to specific abilities
        // is limited to what the token allows, like any delegated user.
        $token = $actor->currentAccessToken();
        $declared = CheckApiPermission::declaredAbilities($token);

        if (($actor->isAdmin() && CheckApiPermission::grantsFullAccess($token)) || $requested === []) {
            return null;
        }

        $held = $actor->getAllPermissions();
        if ($declared !== null) {
            $held = array_intersect($held, $declared);
        }

        $exceeds = array_values(array_diff($requested, $held));

        if ($exceeds !== []) {
            return response()->json([
                'message' => __('You cannot include permissions you do not hold: :permissions', ['permissions' => implode(', ', $exceeds)]),
                'error' => 'forbidden',
            ], 403);
        }

        return null;
    }
}
