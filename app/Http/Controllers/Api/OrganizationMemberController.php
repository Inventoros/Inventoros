<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Domains\Organizations\Services\MemberManagementService;
use App\Domains\Organizations\Services\OrganizationMembershipService;
use App\Http\Controllers\Api\Concerns\HandlesApiResponses;
use App\Http\Controllers\Controller;
use App\Http\Requests\Organizations\StoreMemberRequest;
use App\Http\Requests\Organizations\UpdateMemberRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Resources\Json\JsonResource;

/** @tags Organization Members */
final class OrganizationMemberController extends Controller
{
    use HandlesApiResponses;

    public function __construct(private readonly MemberManagementService $members) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        $filters = $request->validate(['search' => ['nullable', 'string', 'max:255']]);
        $members = $this->members->list($request->user(), $filters['search'] ?? null, $this->perPage($request));

        return JsonResource::collection($members);
    }

    public function store(StoreMemberRequest $request): JsonResponse
    {
        $data = $request->validated();
        $membership = $this->members->addById($request->user(), (int) $data['user_id'], $data['role'], $data['role_ids'] ?? [], $data['warehouse_ids'] ?? null);

        return response()->json([
            'message' => __('Member added.'),
            'data' => $membership->only(['user_id', 'organization_id', 'role']),
        ], 201);
    }

    public function update(UpdateMemberRequest $request): JsonResponse
    {
        $data = $request->validated();
        $this->members->update($request->user(), $request->member, $data['role'] ?? null, $data['role_ids'], $data['warehouse_ids'] ?? null);

        return response()->json(['message' => __('Member access updated.')]);
    }

    public function destroy(Request $request, int $user, OrganizationMembershipService $memberships): JsonResponse
    {
        $actor = $request->user();
        $member = $memberships->members((int) $actor->organization_id)->findOrFail($user);
        $this->members->remove($actor, $member);

        return response()->json(['message' => __('Member withdrawn.')]);
    }
}
