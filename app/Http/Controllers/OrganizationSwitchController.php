<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Auth\Organization;
use App\Services\Organizations\ActiveOrganization;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Switches the signed-in session to another organization the user belongs to
 * (the organization switcher in the top bar). The session id and CSRF token
 * are regenerated before redirecting to a page in the chosen organization.
 */
class OrganizationSwitchController extends Controller
{
    public function __invoke(Request $request, ActiveOrganization $organizations): RedirectResponse
    {
        $validated = $request->validate([
            'organization_id' => ['required', 'integer', 'min:1'],
            'destination' => ['sometimes', Rule::in(['organization.members.index', 'settings.organization.index'])],
        ]);

        $organizationId = (int) $validated['organization_id'];
        // Resolve the row in this session, including when another tab has switched since it was rendered.
        if (isset($validated['destination']) && $request->user()->organization_id === $organizationId) {
            return to_route($validated['destination']);
        }

        try {
            $organizations->switchTo($request, $request->user(), $organizationId);
        } catch (AuthorizationException) {
            abort(403, 'You are not a member of that organization.');
        }

        $name = Organization::query()->whereKey($validated['organization_id'])->value('name');

        return redirect()->route($validated['destination'] ?? 'dashboard')->with('success', __('Switched to :name.', ['name' => $name]));
    }
}
