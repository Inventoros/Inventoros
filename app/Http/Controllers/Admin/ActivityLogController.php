<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Domains\Organizations\Enums\SecurityEvent;
use App\Domains\Organizations\Models\User;
use App\Domains\Organizations\Support\OrganizationCalendar;
use App\Domains\Platform\Models\ActivityLog;
use App\Domains\Reporting\Exports\ActivityLogExport;
use App\Http\Controllers\Controller;
use App\Support\Search;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Controller for managing activity logs.
 *
 * Handles displaying and filtering system activity logs.
 */
class ActivityLogController extends Controller
{
    /**
     * Display a listing of activity logs.
     *
     * @param  Request  $request  The incoming HTTP request
     */
    public function index(Request $request): Response
    {
        $query = ActivityLog::query()
            ->with(['user', 'organization'])
            ->forOrganization($request->user()->organization_id);

        // Filter by user
        if ($request->filled('user_id')) {
            $query->where('user_id', $request->user_id);
        }

        // Filter by category (audit trail of record changes vs security events)
        if ($request->filled('category')) {
            $query->forCategory((string) $request->category);
        }

        // Filter by action
        if ($request->filled('action')) {
            $query->where('action', $request->action);
        }

        // Filter by subject type
        if ($request->filled('subject_type')) {
            $query->where('subject_type', $request->subject_type);
        }

        // Filter by date range: the organization's days, midnight to midnight
        // in its time zone.
        $organization = $request->user()->organization;
        $query
            ->when(OrganizationCalendar::startOfDay($organization, $request->input('date_from')), fn ($q, $from) => $q->where('created_at', '>=', $from))
            ->when(OrganizationCalendar::endOfDay($organization, $request->input('date_to')), fn ($q, $to) => $q->where('created_at', '<=', $to));

        // Search (wildcards in the term are matched literally)
        if ($request->filled('search')) {
            Search::apply($query, ['description'], (string) $request->search);
        }

        $activities = $query->latest()
            ->paginate(config('limits.pagination.large'))
            ->withQueryString();

        // Get filter options
        $users = User::query()->memberOf((int) $request->user()->organization_id)
            ->select('id', 'name')
            ->orderBy('name')
            ->get();

        $actions = ActivityLog::forOrganization($request->user()->organization_id)
            ->select('action')
            ->distinct()
            ->pluck('action');

        $subjectTypes = ActivityLog::forOrganization($request->user()->organization_id)
            ->select('subject_type')
            ->distinct()
            ->pluck('subject_type')
            ->map(function ($type) {
                return [
                    'value' => $type,
                    'label' => class_basename($type),
                ];
            });

        return Inertia::render('Admin/ActivityLog/Index', [
            'activities' => $activities,
            'filters' => $request->only(['user_id', 'category', 'action', 'subject_type', 'date_from', 'date_to', 'search']),
            'categories' => [
                ['value' => ActivityLog::CATEGORY_AUDIT, 'label' => __('Record changes')],
                ['value' => ActivityLog::CATEGORY_SECURITY, 'label' => __('Security')],
            ],
            'securityEvents' => SecurityEvent::options(),
            'users' => $users,
            'actions' => $actions,
            'subjectTypes' => $subjectTypes,
        ]);
    }

    /**
     * Export activity logs to CSV or XLSX.
     *
     * @param  Request  $request  The incoming HTTP request with optional filters
     * @return BinaryFileResponse
     */
    public function export(Request $request)
    {
        $organizationId = $request->user()->organization_id;

        $filters = $request->only(['date_from', 'date_to', 'user_id', 'action', 'category']);

        $format = $request->input('format', 'xlsx');
        $extension = $format === 'csv' ? 'csv' : 'xlsx';
        $filename = 'activity_log_'.now()->format('Y-m-d_His').'.'.$extension;

        return Excel::download(
            new ActivityLogExport($organizationId, $filters),
            $filename
        );
    }
}
