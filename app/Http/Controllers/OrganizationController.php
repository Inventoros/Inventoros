<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\Permission;
use App\Http\Requests\Organizations\StoreOrganizationRequest;
use App\Models\Auth\Organization;
use App\Models\User;
use App\Services\Organizations\ActiveOrganization;
use App\Services\Organizations\OrganizationMembershipService;
use App\Services\WarehouseService;
use App\Support\OrganizationCreation;
use DateTimeZone;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

final class OrganizationController extends Controller
{
    public function create(Request $request): Response
    {
        abort_unless(OrganizationCreation::allows($request->user()), 403);

        return Inertia::render('Organizations/Create', [
            'timezone' => $request->user()->organization?->timezone ?: 'UTC',
            'timezones' => DateTimeZone::listIdentifiers(),
            'pluginComponents' => plugin_slots('organizations.create', ['before-submit']),
        ]);
    }

    public function store(
        StoreOrganizationRequest $request,
        OrganizationMembershipService $memberships,
        ActiveOrganization $active,
        WarehouseService $warehouses,
    ): RedirectResponse {
        $actor = $request->user();
        $data = $request->validated();

        $organization = DB::transaction(function () use ($actor, $data, $memberships, $active, $warehouses): Organization {
            $organization = $memberships->createOrganization(Arr::only($data, ['name', 'currency', 'timezone']), $actor, $actor, [
                'source' => 'web',
                'created_from_organization_id' => $actor->organization_id,
                'plugins' => $data['plugins'] ?? [],
            ]);

            if ($data['create_warehouse'] ?? false) {
                $active->runAs($actor, $organization->id, [Permission::CREATE_WAREHOUSES],
                    fn (User $member) => $warehouses->create($member, ['name' => $data['warehouse_name']]));
            }

            return $organization;
        });

        $active->switchTo($request, $actor, $organization->id);

        return redirect()->route('organization.members.index')->with('success', __('Organization created successfully.'));
    }
}
