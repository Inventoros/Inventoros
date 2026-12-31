<?php

declare(strict_types=1);

namespace App\Http\Controllers\Scanning;

use App\Domains\Catalog\Services\BarcodeService;
use App\Domains\Fulfillment\Models\Shipment;
use App\Domains\Organizations\Enums\Permission;
use App\Domains\Organizations\Models\User;
use App\Domains\Sales\Models\Order;
use App\Domains\Scanning\Models\Scan;
use App\Domains\Scanning\Models\ScanSession;
use App\Domains\Scanning\Support\Commands;
use App\Domains\Scanning\Support\PendingUndo;
use App\Domains\Scanning\Support\StationPermissions;
use App\Domains\Stock\Services\WarehouseAccessService;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The scan station's pages: the station itself, the printable command sheet
 * and the scan history. Each needs view_products (route middleware); what a
 * user may do at the station is checked per workflow by StationController.
 */
final class StationPageController extends Controller
{
    /** History rows shown at most. */
    private const HISTORY_LIMIT = 200;

    /** Open sessions listed for an admin at most. */
    private const OPEN_SESSIONS_LIMIT = 100;

    public function station(Request $request): Response
    {
        /** @var User $user */
        $user = $request->user();

        return Inertia::render('Scanning/Station', [
            'workflows' => StationPermissions::workflowsFor($user),
            'canReceiveBlind' => StationPermissions::allows($user, 'receive'),
            'canReceivePo' => StationPermissions::allows($user, 'receive', 'purchase_order'),
            'canVerifyWithoutSerial' => $user->hasPermission(Permission::VERIFY_WITHOUT_SERIAL),
            'reasons' => Commands::REASONS,
            'urls' => [
                'resolve' => route('scan.resolve'),
                'sessions' => route('scan.sessions.store'),
                'commands' => route('scan.commands'),
                'history' => route('scan.history'),
            ],
        ]);
    }

    /**
     * Command barcodes as Code 128 SVG data URIs, drawn by the same
     * BarcodeService as product labels.
     */
    public function commandSheet(BarcodeService $barcodes): Response
    {
        $groups = [];

        foreach (Commands::sheet() as $group => $codes) {
            $groups[$group] = array_map(static fn (string $code) => [
                'code' => $code,
                'image' => 'data:image/svg+xml;base64,'.base64_encode($barcodes->generateSVG($code, 2, 60)),
            ], $codes);
        }

        return Inertia::render('Scanning/CommandSheet', [
            'groups' => $groups,
            'stationUrl' => route('scan.station'),
        ]);
    }

    /**
     * The latest scans: everyone's in the organization for an admin, the
     * viewer's own otherwise. An admin also sees every open session, with a
     * way to cancel one someone left open.
     */
    public function history(Request $request): Response
    {
        /** @var User $user */
        $user = $request->user();
        // A crafted ?workflow[]= arrives as a list: ignore it like any unknown filter.
        $workflow = $request->query('workflow', '');
        $workflow = is_string($workflow) ? $workflow : '';
        $known = array_key_exists($workflow, StationPermissions::WORKFLOWS);

        $scans = Scan::forOrganization((int) $user->organization_id)
            ->with('user:id,name')
            ->when(! $user->isAdmin(), fn ($query) => $query->where('user_id', $user->id))
            ->when($known, fn ($query) => $query->where('workflow', $workflow))
            ->where('action', '!=', 'pending')
            ->latest('id')
            ->limit(self::HISTORY_LIMIT)
            ->get();
        $undoStates = PendingUndo::states($scans);
        $resolvable = $this->resolvable($user, $scans);
        $scans = $scans
            ->map(fn (Scan $scan) => $scan->toStation($undoStates[$scan->id] ?? null) + [
                'user' => $scan->user?->name,
                'session_id' => $scan->scan_session_id,
            ] + (in_array($scan->id, $resolvable, true) ? [
                'resolve_url' => route('scan.sessions.unreadable.serial', ['session' => $scan->scan_session_id, 'scan' => $scan->id]),
            ] : []))
            ->all();

        return Inertia::render('Scanning/History', [
            'scans' => $scans,
            'workflow' => $known ? $workflow : '',
            'workflows' => array_keys(StationPermissions::WORKFLOWS),
            'allUsers' => $user->isAdmin(),
            'openSessions' => $user->isAdmin() ? $this->openSessions($user) : [],
            'stationUrl' => route('scan.station'),
        ]);
    }

    /**
     * Units verified without their serial whose serial this user may record
     * now: the verification is finished, the scan is not undone and nothing
     * recorded its serial yet. The server checks everything again.
     *
     * @param  Collection<int, Scan>  $scans
     * @return list<int> scan ids
     */
    private function resolvable(User $user, Collection $scans): array
    {
        if (! $user->hasPermission(Permission::VERIFY_WITHOUT_SERIAL) || ! $user->hasPermission('edit_products')) {
            return [];
        }

        $overrides = $scans->filter(fn (Scan $scan) => $scan->action === 'verify'
            && $scan->outcome === Scan::RECORDED
            && $scan->undone_at === null
            && ($scan->undo_data['unreadable'] ?? false));
        if ($overrides->isEmpty()) {
            return [];
        }

        $sessions = ScanSession::forOrganization((int) $user->organization_id)
            ->whereIn('id', $overrides->pluck('scan_session_id')->unique()->all())
            ->where('status', ScanSession::COMPLETED)
            ->get(['id', 'organization_id', 'workflow', 'reference_type', 'reference_id'])
            ->filter(fn (ScanSession $session) => StationPermissions::allows($user, $session->workflow, $session->reference_type)
                && $this->canAccessDocument($user, $session))
            ->keyBy('id');

        $resolved = Scan::forOrganization((int) $user->organization_id)
            ->whereIn('scan_session_id', $sessions->keys()->all())
            ->where('action', 'resolve_serial')
            ->where('outcome', '!=', Scan::REFUSED)
            ->where('effect_type', 'scan')
            ->pluck('effect_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        return $overrides
            ->filter(fn (Scan $scan) => $sessions->has($scan->scan_session_id) && ! in_array($scan->id, $resolved, true))
            ->map(fn (Scan $scan) => (int) $scan->id)
            ->values()
            ->all();
    }

    /**
     * The warehouse rule the station applies to a session's document.
     */
    private function canAccessDocument(User $user, ScanSession $session): bool
    {
        $access = app(WarehouseAccessService::class);
        if (! $access->isRestricted($user)) {
            return true;
        }

        $model = $session->reference_type === 'shipment' ? Shipment::class : Order::class;

        return $access->canAccessDocument($user, $model::withoutGlobalScopes()
            ->where('organization_id', $session->organization_id)
            ->find($session->reference_id));
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function openSessions(User $user): array
    {
        return ScanSession::forOrganization((int) $user->organization_id)
            ->with('user:id,name')
            ->where('status', ScanSession::OPEN)
            ->latest('id')
            ->limit(self::OPEN_SESSIONS_LIMIT)
            ->get()
            ->map(fn (ScanSession $session) => [
                'id' => $session->id,
                'workflow' => $session->workflow,
                'user' => $session->user?->name,
                'reference' => $session->reference_label,
                'created_at' => $session->created_at?->toIso8601String(),
                'cancel_url' => route('scan.sessions.cancel', $session->id),
            ])
            ->values()
            ->all();
    }
}
