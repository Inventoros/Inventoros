<?php

declare(strict_types=1);

namespace App\Http\Controllers\Scanning;

use App\Domains\Organizations\Models\User;
use App\Domains\Purchasing\Models\PurchaseOrderItem;
use App\Domains\Scanning\Exceptions\StationRefusal;
use App\Domains\Scanning\Models\Scan;
use App\Domains\Scanning\Models\ScanSession;
use App\Domains\Scanning\Models\ScanSessionLine;
use App\Domains\Scanning\Services\PickTrackedUnits;
use App\Domains\Scanning\Services\ScanResolver;
use App\Domains\Scanning\Services\StationPresenter;
use App\Domains\Scanning\Services\StationService;
use App\Domains\Scanning\Support\Commands;
use App\Domains\Scanning\Support\PendingUndo;
use App\Domains\Scanning\Support\StationPermissions;
use App\Domains\Stock\Models\StockAudit;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * JSON endpoints of the scan station. Every request is signed in, and every
 * one checks the workflow's core permissions again on the server.
 */
final class StationController extends Controller
{
    public function __construct(
        private readonly StationService $station,
        private readonly StationPresenter $presenter,
        private readonly PickTrackedUnits $trackedUnits,
    ) {}

    public function resolve(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        abort_unless($user->hasPermission('view_products'), 403);

        $validated = $request->validate([
            'code' => ['required', 'string', 'max:2048'],
            'expect' => ['nullable', 'string', 'in:'.implode(',', ScanResolver::DOCUMENTS)],
            'session_id' => ['nullable', 'integer'],
        ]);

        $session = isset($validated['session_id']) ? $this->ownSession($user, (int) $validated['session_id']) : null;
        if ($session !== null) {
            $this->station->authorizeSession($user, $session);
        }

        // Picking and verifying look batch numbers up among the order's
        // products first: a batch number may be shared by several products.
        $productIds = $session !== null && $session->isOpen() ? $this->trackedUnits->productIdsFor($session) : null;

        $result = $this->presenter->lookup(
            $user,
            $validated['code'],
            $validated['expect'] ?? null,
            $productIds,
            $session !== null && $session->isOpen() ? $session->workflow : null,
        );

        if ($result !== null && $session !== null && $session->isOpen()) {
            if ($session->workflow === 'identify' && $result['type'] === 'product' && StationPermissions::allows($user, 'identify')) {
                $result['details'] = $this->presenter->productDetails($user, $result['product']['id'], $result['variant']['id'] ?? null);
            }

            if (in_array($session->workflow, ['locate', 'identify'], true) && $result['type'] === 'location' && StationPermissions::allows($user, 'locate')) {
                $result['contents'] = $this->presenter->locationContents($user, $result['location']['id']);
            }
        }

        if ($session !== null && $session->isOpen() && in_array($session->workflow, ['identify', 'locate'], true)) {
            $this->station->recordLookup($user, $session, $validated['code'], $result);
        }

        if ($result === null) {
            return response()->json([
                'found' => false,
                'message' => __('Nothing matches :code.', ['code' => mb_substr($validated['code'], 0, 80)]),
            ], 404);
        }

        return response()->json(['found' => true] + $result);
    }

    public function open(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $validated = $request->validate([
            'workflow' => ['required', 'string', 'in:'.implode(',', array_keys(StationPermissions::WORKFLOWS))],
            'document_type' => ['nullable', 'string', 'in:'.implode(',', ScanResolver::DOCUMENTS)],
            'document_id' => ['nullable', 'integer', 'min:1'],
        ]);

        try {
            $session = $this->station->open(
                $user,
                $validated['workflow'],
                $validated['document_type'] ?? null,
                isset($validated['document_id']) ? (int) $validated['document_id'] : null,
            );
        } catch (StationRefusal $e) {
            return $this->refused($e->getMessage(), refusalCode: $e->refusalCode);
        }

        // A pick reopened on an order held since it started: say why it
        // cannot be picked now, so the picker can abandon it.
        return response()->json($this->state($user, $session) + ['hold' => $this->station->pickHold($session)]);
    }

    public function show(Request $request, int $session): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $model = $this->ownSession($user, $session);
        $this->station->authorizeSession($user, $model);

        return response()->json($this->state($user, $model));
    }

    public function commit(Request $request, int $session): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $model = $this->ownSession($user, $session);

        $validated = $request->validate([
            'client_id' => ['required', 'string', 'max:64', 'regex:/^[A-Za-z0-9_-]+$/'],
            'code' => ['nullable', 'string', 'max:255'],
            'product_id' => ['nullable', 'integer'],
            'variant_id' => ['nullable', 'integer'],
            'serial_id' => ['nullable', 'integer'],
            'batch_id' => ['nullable', 'integer'],
            'location_id' => ['nullable', 'integer'],
            'to_location_id' => ['nullable', 'integer'],
            'quantity' => ['nullable', 'integer', 'between:-99999,99999'],
            'type' => ['nullable', 'string', 'in:'.implode(',', Commands::REASONS)],
            'reason' => ['nullable', 'string', 'max:255'],
            'reset' => ['nullable', 'boolean'],
            'serial_unreadable' => ['nullable', 'boolean'],
        ]);

        try {
            $result = $this->station->commit($user, $model, $validated);
        } catch (StationRefusal $e) {
            return $this->refused($e->getMessage(), refusalCode: $e->refusalCode);
        }

        return $this->scanResponse($user, $model, $result);
    }

    public function undo(Request $request, int $scan): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $validated = $request->validate([
            'client_id' => ['required', 'string', 'max:64', 'regex:/^[A-Za-z0-9_-]+$/'],
        ]);

        $original = Scan::forOrganization((int) $user->organization_id)->findOrFail($scan);

        try {
            $result = $this->station->undo($user, $original, $validated['client_id']);
        } catch (StationRefusal $e) {
            return $this->refused($e->getMessage(), refusalCode: $e->refusalCode);
        }

        return $this->scanResponse($user, $original->session, $result);
    }

    /**
     * Record the serial of a unit a finished verification took without it
     * (Unreadable). Any user of the organization with the permissions
     * StationService::resolveUnreadable() checks may do it, not only the one
     * who verified.
     */
    public function resolveUnreadable(Request $request, int $session, int $scan): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $validated = $request->validate([
            'client_id' => ['nullable', 'string', 'max:64', 'regex:/^[A-Za-z0-9_-]+$/'],
            'serial_id' => ['nullable', 'integer', 'required_without:serial'],
            'serial' => ['nullable', 'string', 'max:255', 'required_without:serial_id'],
        ]);

        $model = ScanSession::forOrganization((int) $user->organization_id)->findOrFail($session);
        $original = Scan::forOrganization((int) $user->organization_id)->where('scan_session_id', $model->id)->findOrFail($scan);

        try {
            $result = $this->station->resolveUnreadable($user, $model, $original, [
                // Without one, a repeat is not recognised but is refused as
                // already recorded.
                'client_id' => $validated['client_id'] ?? 'resolve-'.bin2hex(random_bytes(12)),
            ] + $validated);
        } catch (StationRefusal $e) {
            return $this->refused($e->getMessage(), refusalCode: $e->refusalCode);
        }

        return $this->scanResponse($user, $model, $result);
    }

    /**
     * Finish a session. A verification may ask to record the free serials it
     * scanned on their order lines (record_serials, "Record scanned serials");
     * without it, Verify changes nothing in core.
     */
    public function complete(Request $request, int $session): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $validated = $request->validate([
            'record_serials' => ['nullable', 'boolean'],
        ]);

        try {
            $model = $this->station->complete($user, $this->ownSession($user, $session), (bool) ($validated['record_serials'] ?? false));
        } catch (StationRefusal $e) {
            return $this->refused($e->getMessage(), $e->rescan, $e->refusalCode);
        }

        return response()->json($this->state($user, $model));
    }

    /**
     * Cancel a session: the user's own, or, for an admin, anyone's in the
     * organization (StationService checks which).
     */
    public function cancel(Request $request, int $session): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $model = ScanSession::forOrganization((int) $user->organization_id)->findOrFail($session);

        return response()->json($this->state($user, $this->station->cancel($user, $model)));
    }

    /**
     * @param  array{scan: Scan, duplicate: bool}  $result
     */
    private function scanResponse(User $user, ?ScanSession $session, array $result): JsonResponse
    {
        $scan = $result['scan'];

        return response()->json([
            'scan' => $scan->toStation(PendingUndo::state($scan)),
            'duplicate' => $result['duplicate'],
        ] + ($session ? $this->state($user, $session->fresh()) : []), $scan->outcome === Scan::REFUSED ? 422 : 200);
    }

    /**
     * @param  list<array<string, mixed>>  $rescan  units a refused pick completion asks to rescan
     * @param  string|null  $refusalCode  machine-readable reason, when the refusal has one
     */
    private function refused(string $message, array $rescan = [], ?string $refusalCode = null): JsonResponse
    {
        return response()->json(['message' => $message, 'refused' => true]
            + ($rescan === [] ? [] : ['rescan' => $rescan])
            + ($refusalCode === null ? [] : ['refusal_code' => $refusalCode]), 422);
    }

    private function ownSession(User $user, int $id): ScanSession
    {
        $session = ScanSession::forOrganization((int) $user->organization_id)->findOrFail($id);

        abort_unless($session->user_id === $user->id, 403);

        return $session;
    }

    /**
     * The session's latest scans, with held undos resolved read-only.
     *
     * @return list<array<string, mixed>>
     */
    private function history(User $user, ScanSession $session): array
    {
        $scans = Scan::forOrganization((int) $user->organization_id)
            ->where('scan_session_id', $session->id)
            ->latest('id')
            ->limit(15)
            ->get();
        $undoStates = PendingUndo::states($scans);

        return $scans
            ->map(fn (Scan $scan) => $scan->toStation($undoStates[$scan->id] ?? null) + ['undo_url' => route('scan.scans.undo', $scan->id)])
            ->values()
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    private function state(User $user, ScanSession $session): array
    {
        // What each line records (serial, batch or nothing) and the units
        // scanned on it.
        $details = in_array($session->workflow, ['pick', 'verify'], true) ? $this->trackedUnits->lineDetails($session) : [];

        $state = [
            'session' => [
                'id' => $session->id,
                'workflow' => $session->workflow,
                'status' => $session->status,
                'reference' => $session->reference_type ? [
                    'type' => $session->reference_type,
                    'id' => $session->reference_id,
                    'label' => $session->reference_label,
                ] : null,
                'shipment_id' => $session->shipment_id,
                'shipment_url' => $session->shipment_id ? route('orders.show', $session->reference_id) : null,
                'summary' => $session->summary,
                'lines' => ScanSessionLine::where('scan_session_id', $session->id)->orderBy('id')->get()
                    ->map(fn (ScanSessionLine $line) => $line->toStation() + ($details[$line->id] ?? ['tracking' => null, 'units' => []]))->all(),
                'urls' => [
                    'show' => route('scan.sessions.show', $session->id),
                    'scans' => route('scan.sessions.scans', $session->id),
                    'complete' => route('scan.sessions.complete', $session->id),
                    'cancel' => route('scan.sessions.cancel', $session->id),
                ],
            ],
            'history' => $this->history($user, $session),
        ];

        // A verification says how many free serials it scanned, which "Record
        // scanned serials" on Done would write, and whether this user may.
        if ($session->workflow === 'verify' && $session->isOpen()) {
            $state['session']['record_serials'] = $this->trackedUnits->recordableSerials($user, $session);
        }

        if ($session->reference_type === 'purchase_order') {
            $state['purchase_order_lines'] = PurchaseOrderItem::query()
                ->where('purchase_order_id', $session->reference_id)
                ->whereHas('purchaseOrder', fn ($q) => $q->withoutGlobalScopes()->where('organization_id', $user->organization_id))
                ->orderBy('id')
                ->get()
                ->map(fn (PurchaseOrderItem $item) => [
                    'id' => $item->id,
                    'sku' => $item->sku,
                    'name' => $item->product_name,
                    'ordered' => (int) $item->quantity_ordered,
                    'received' => (int) $item->quantity_received,
                    'remaining' => $item->remaining_quantity,
                ])
                ->all();
        }

        if ($session->reference_type === 'stock_audit') {
            $audit = StockAudit::withoutGlobalScopes()->where('organization_id', $user->organization_id)->find($session->reference_id);
            if ($audit !== null) {
                $state['audit'] = [
                    'status' => $audit->status,
                    'total' => $audit->items()->count(),
                    'counted' => $audit->items()->whereNotNull('counted_quantity')->count(),
                ];
            }
        }

        return $state;
    }
}
