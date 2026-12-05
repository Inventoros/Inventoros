<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Domains\Organizations\Models\OrganizationInvitation;
use App\Domains\Organizations\Services\OrganizationInvitationService;
use App\Http\Controllers\Api\Concerns\HandlesApiResponses;
use App\Http\Controllers\Controller;
use App\Http\Requests\Organizations\StoreInvitationRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Resources\Json\JsonResource;

/** @tags Organization Invitations */
final class OrganizationInvitationController extends Controller
{
    use HandlesApiResponses;

    public function __construct(private readonly OrganizationInvitationService $invitations) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        $pending = OrganizationInvitation::pending()->where('organization_id', $request->user()->organization_id)
            ->latest('id')->paginate($this->perPage($request), ['id', 'email', 'name', 'role', 'created_at', 'expires_at'])
            ->withQueryString();

        return JsonResource::collection($pending);
    }

    public function store(StoreInvitationRequest $request): JsonResponse
    {
        $data = $request->validated();
        $invitation = $this->invitations->invite($request->user(), $data['email'], $data['name'] ?? null, $data['role'], $data['role_ids'] ?? [], $data['warehouse_ids'] ?? null);

        return response()->json(['message' => $invitation->sentMessage()], 201);
    }

    public function destroy(Request $request, int $invitation): JsonResponse
    {
        $actor = $request->user();
        $pending = OrganizationInvitation::pending()->where('organization_id', $actor->organization_id)->findOrFail($invitation);
        $this->invitations->revoke($actor, $pending);

        return response()->json(['message' => __('Invitation revoked.')]);
    }
}
