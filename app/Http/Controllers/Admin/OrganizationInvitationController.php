<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Domains\Organizations\Models\OrganizationInvitation;
use App\Domains\Organizations\Services\OrganizationInvitationService;
use App\Http\Controllers\Controller;
use App\Http\Requests\Organizations\StoreInvitationRequest;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

final class OrganizationInvitationController extends Controller
{
    public function __construct(private readonly OrganizationInvitationService $invitations) {}

    public function store(StoreInvitationRequest $request): RedirectResponse
    {
        $data = $request->validated();

        return $this->sent($this->invitations->invite($request->user(), $data['email'], $data['name'] ?? null, $data['role'], $data['role_ids'] ?? [], $data['warehouse_ids'] ?? null));
    }

    public function resend(Request $request, OrganizationInvitation $invitation): RedirectResponse
    {
        return $this->sent($this->invitations->resend($request->user(), $invitation));
    }

    private function sent(OrganizationInvitation $invitation): RedirectResponse
    {
        return to_route('organization.members.index')
            ->with($invitation->emailFailed ? 'warning' : 'success', $invitation->sentMessage());
    }

    public function destroy(Request $request, OrganizationInvitation $invitation): RedirectResponse
    {
        $this->invitations->revoke($request->user(), $invitation);

        return to_route('organization.members.index')->with('success', __('Invitation revoked.'));
    }
}
