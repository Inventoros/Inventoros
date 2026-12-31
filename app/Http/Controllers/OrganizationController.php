<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Domains\Organizations\Enums\Permission;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\User;
use App\Domains\Organizations\Services\ActiveOrganization;
use App\Domains\Organizations\Services\OrganizationMembershipService;
use App\Domains\Organizations\Support\OrganizationCreation;
use App\Domains\Reporting\Services\OrganizationOverviewService;
use App\Domains\Stock\Services\WarehouseService;
use App\Http\Requests\Organizations\StoreOrganizationRequest;
use App\Support\Search;
use DateTimeZone;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

final class OrganizationController extends Controller
{
    public function index(
        Request $request,
        OrganizationMembershipService $memberships,
        ActiveOrganization $active,
        OrganizationOverviewService $overview,
    ): Response {
        $viewer = $request->user();
        $query = $memberships->organizationsForQuery($viewer);
        abort_unless(OrganizationCreation::allows($viewer) || (clone $query)->limit(2)->pluck('id')->count() === 2, 403);

        $filters = $request->validate(['search' => ['nullable', 'string', 'max:255']]);
        $search = $filters['search'] ?? '';
        // Wildcards in the term are matched literally, as in every other search.
        $page = $query->when($search !== '', fn ($q) => Search::apply($q, ['name'], $search))
            ->paginate(25)->withQueryString();
        $organizations = collect($page->items());

        return Inertia::render('Organizations/Index', [
            'organizations' => fn () => $page->through(function (Organization $organization) use ($viewer, $active): array {
                $member = $active->userIn($viewer, $organization->id);

                return [
                    'id' => $organization->id,
                    'name' => $organization->name,
                    'home' => $organization->id === $viewer->homeOrganizationId(),
                    'role' => $member?->role,
                    'canManageMembers' => $member?->hasPermission(Permission::MANAGE_MEMBERS) ?? false,
                    'canViewSettings' => $member?->hasPermission(Permission::VIEW_SETTINGS) ?? false,
                ];
            }),
            'filters' => ['search' => $search],
            'metrics' => Inertia::defer(fn () => $overview->metrics($viewer, $organizations)),
            'pluginComponents' => fn () => plugin_slots('organizations.index', ['header', 'organization-actions']),
        ]);
    }

    public function none(Request $request): Response|RedirectResponse
    {
        return $request->user()->organization_id === null
            ? Inertia::render('Organizations/None')
            : to_route('dashboard');
    }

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
