<?php

declare(strict_types=1);

namespace Tests\Feature\Scanning;

use App\Domains\Fulfillment\Services\ShipmentService;
use App\Domains\Organizations\Models\User;
use App\Domains\Scanning\Models\Scan;
use App\Domains\Scanning\Models\ScanSession;
use App\Domains\Scanning\Support\StationPermissions;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Tests\Feature\Scanning\Concerns\StationWorld;
use Tests\TestCase;

final class PermissionsAndIsolationTest extends TestCase
{
    use RefreshDatabase;
    use StationWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWorld();
    }

    /**
     * Every way to open a workflow: [workflow, document type, document id,
     * the core permissions it needs].
     *
     * @return list<array{0: string, 1: string|null, 2: int|null, 3: list<string>}>
     */
    private function workflowCases(): array
    {
        $po = $this->sentPurchaseOrder([[$this->bolt, 5]]);
        $order = $this->order([[$this->bolt, 3]]);
        $this->actingAs($this->admin);
        $shipment = app(ShipmentService::class)->create($order, ['carrier' => 'manual', 'items' => [['order_item_id' => $order->items[0]->id, 'quantity' => 1]]], $this->admin);
        $this->app['auth']->forgetGuards();
        $audit = $this->auditInProgress([$this->bolt->id]);

        return [
            ['identify', null, null, ['view_products']],
            ['locate', null, null, ['view_products']],
            ['receive', 'purchase_order', $po->id, ['receive_purchase_orders']],
            ['receive', null, null, ['manage_stock']],
            ['move', null, null, ['transfer_stock']],
            ['adjust', null, null, ['manage_stock']],
            ['pick', 'order', $order->id, ['view_orders', 'create_shipments']],
            ['verify', 'order', $order->id, ['view_orders']],
            ['verify', 'shipment', $shipment->id, ['view_orders', 'view_shipments']],
            ['count', 'stock_audit', $audit->id, ['manage_stock_audits']],
        ];
    }

    public function test_core_permissions_alone_open_each_workflow(): void
    {
        $cases = $this->workflowCases();
        $this->assertEqualsCanonicalizing(array_keys(StationPermissions::WORKFLOWS), array_values(array_unique(array_column($cases, 0))));

        foreach ($cases as [$workflow, $type, $id, $permissions]) {
            $this->openSession($this->worker($permissions), $workflow, $type, $id)
                ->assertOk()
                ->assertJsonPath('session.workflow', $workflow)
                ->assertJsonPath('session.status', 'open');
        }
    }

    public function test_missing_core_permission_refuses_workflow(): void
    {
        foreach ($this->workflowCases() as [$workflow, $type, $id, $permissions]) {
            foreach ($permissions as $missing) {
                $user = $this->worker(array_values(array_diff($permissions, [$missing])));

                $response = $this->openSession($user, $workflow, $type, $id);
                $this->assertSame(403, $response->status(), "{$workflow} ({$type}) without {$missing}");
            }
        }

        $this->assertSame(0, ScanSession::count());
    }

    public function test_members_without_permissions_are_refused_and_guests_sign_in(): void
    {
        $this->openSession($this->member, 'identify')->assertForbidden();
        $this->resolveCode($this->member, 'BOLT-1')->assertForbidden();

        $this->app['auth']->forgetGuards();
        auth()->logout();
        $this->postJson('/scan/sessions', ['workflow' => 'identify'])->assertUnauthorized();
    }

    public function test_the_json_routes_are_named_and_throttled(): void
    {
        $expected = [
            'scan.resolve' => ['POST', 'scan/resolve'],
            'scan.sessions.store' => ['POST', 'scan/sessions'],
            'scan.sessions.show' => ['GET', 'scan/sessions/{session}'],
            'scan.sessions.scans' => ['POST', 'scan/sessions/{session}/scans'],
            'scan.sessions.complete' => ['POST', 'scan/sessions/{session}/complete'],
            'scan.sessions.cancel' => ['POST', 'scan/sessions/{session}/cancel'],
            'scan.scans.undo' => ['POST', 'scan/scans/{scan}/undo'],
        ];

        foreach ($expected as $name => [$method, $uri]) {
            $route = Route::getRoutes()->getByName($name);
            $this->assertNotNull($route, $name);
            $this->assertSame($uri, $route->uri(), $name);
            $this->assertContains($method, $route->methods(), $name);
            $this->assertContains('auth', $route->gatherMiddleware(), $name);
            $this->assertContains('throttle:600,1,scan', $route->gatherMiddleware(), $name);
        }
    }

    public function test_an_id_too_large_for_an_integer_is_not_found_rather_than_a_server_error(): void
    {
        $user = $this->workerFor('adjust');
        $huge = '99999999999999999999';

        $this->actingAs($user)->getJson("/scan/sessions/{$huge}")->assertNotFound();
        $this->actingAs($user)->postJson("/scan/sessions/{$huge}/scans", ['client_id' => 'c-1'])->assertNotFound();
        $this->actingAs($user)->postJson("/scan/sessions/{$huge}/complete")->assertNotFound();
        $this->actingAs($user)->postJson("/scan/sessions/{$huge}/cancel")->assertNotFound();
        $this->actingAs($user)->postJson("/scan/scans/{$huge}/undo", ['client_id' => 'c-2'])->assertNotFound();
        $this->actingAs($user)->postJson("/scan/sessions/{$huge}/unreadable/{$huge}/serial", ['serial' => 'S-1'])->assertNotFound();
        $this->actingAs($this->admin)->post("/approvals/purchase_order/{$huge}/approve")->assertNotFound();
        $this->actingAs($this->admin)->post("/approvals/purchase_order/{$huge}/reject", ['notes' => 'No'])->assertNotFound();
    }

    public function test_another_organization_cannot_use_or_undo_this_organizations_sessions(): void
    {
        $user = $this->workerFor('adjust');
        $session = $this->sessionId($user, 'adjust');
        $scanId = $this->scan($user, $session, ['product_id' => $this->bolt->id, 'quantity' => 1, 'type' => 'manual'])->json('scan.id');

        $globex = $this->makeOrganization('Globex');
        $outsider = $this->makeUser($globex, 'admin');

        $this->scan($outsider, $session, ['product_id' => $this->bolt->id, 'quantity' => 5, 'type' => 'manual'])->assertNotFound();
        $this->undo($outsider, $scanId)->assertNotFound();
        $this->complete($outsider, $session)->assertNotFound();
        $this->cancel($outsider, $session)->assertNotFound();
        $this->app['auth']->forgetGuards();
        $this->actingAs($outsider)->getJson("/scan/sessions/{$session}")->assertNotFound();

        // Their own session cannot reach our product either.
        $theirs = $this->sessionId($outsider, 'adjust');
        $this->scan($outsider, $theirs, ['product_id' => $this->bolt->id, 'quantity' => 5, 'type' => 'manual'])->assertStatus(422);

        $this->assertSame(11, (int) $this->bolt->fresh()->stock);
        $this->assertSame(ScanSession::OPEN, ScanSession::find($session)->status);
    }

    public function test_a_colleagues_session_is_not_usable(): void
    {
        $user = $this->workerFor('adjust');
        $colleague = $this->workerFor('adjust');
        $session = $this->sessionId($user, 'adjust');

        $this->scan($colleague, $session, ['product_id' => $this->bolt->id, 'quantity' => 1, 'type' => 'manual'])->assertForbidden();
        $this->complete($colleague, $session)->assertForbidden();
        $this->cancel($colleague, $session)->assertForbidden();
        $this->assertSame(10, (int) $this->bolt->fresh()->stock);
        $this->assertSame(ScanSession::OPEN, ScanSession::find($session)->status);
    }

    public function test_a_colleagues_client_id_does_not_return_their_scan(): void
    {
        // The idempotency key is unique per organization. A colleague who
        // sends the same key must not get this user's scan back as a
        // "duplicate" (its message names their bin and stock), and their own
        // scan must not pass for applied.
        $user = $this->workerFor('adjust');
        $colleague = $this->workerFor('adjust');
        $session = $this->sessionId($user, 'adjust');
        $theirs = $this->sessionId($colleague, 'adjust');
        $this->scan($user, $session, ['product_id' => $this->bolt->id, 'location_id' => $this->binA->id, 'quantity' => -4, 'type' => 'damage'], 'shared-key')
            ->assertOk()->assertJsonPath('scan.outcome', 'applied');

        $this->scan($colleague, $theirs, ['product_id' => $this->bolt->id, 'location_id' => $this->binA->id, 'quantity' => -1, 'type' => 'damage'], 'shared-key')
            ->assertStatus(422)
            ->assertJsonMissingPath('scan.id');

        $this->assertSame(6, (int) $this->bolt->fresh()->stock);
        $this->assertSame(1, Scan::where('client_id', 'shared-key')->count());
    }

    public function test_a_colleague_taking_the_client_id_at_the_same_moment_does_not_return_their_scan(): void
    {
        // Both requests pass the "already used?" check; the colleague's row
        // lands first, so this one's claim hits the unique key.
        $user = $this->workerFor('adjust');
        $colleague = $this->workerFor('adjust');
        $session = $this->sessionId($user, 'adjust');
        $this->raceClientId($colleague, 'race-key', fn (QueryExecuted $q) => str_starts_with(strtolower($q->sql), 'select')
            && str_contains($q->sql, 'client_id'), 2);

        $this->scan($user, $session, ['product_id' => $this->bolt->id, 'location_id' => $this->binA->id, 'quantity' => -1, 'type' => 'damage'], 'race-key')
            ->assertStatus(422)
            ->assertJsonMissingPath('scan.id');

        $this->assertSame(10, (int) $this->bolt->fresh()->stock);
        $this->assertSame([$colleague->id], Scan::where('client_id', 'race-key')->pluck('user_id')->map(fn ($id) => (int) $id)->all());
    }

    public function test_a_colleague_taking_the_client_id_before_a_refusal_is_stored_does_not_return_their_scan(): void
    {
        // The scan is refused (more than the bin holds); the colleague's row
        // lands between the rollback and the stored refusal.
        $user = $this->workerFor('adjust');
        $colleague = $this->workerFor('adjust');
        $session = $this->sessionId($user, 'adjust');
        $rival = false;
        Event::listen(TransactionRolledBack::class, function () use ($colleague, &$rival): void {
            // The scan's own transaction, not an inner one: its claim is gone.
            if (! $rival && ! Scan::where('client_id', 'refusal-key')->exists()) {
                $rival = true;
                $this->rivalScan($colleague, 'refusal-key');
            }
        });

        $this->scan($user, $session, ['product_id' => $this->bolt->id, 'location_id' => $this->binA->id, 'quantity' => -50, 'type' => 'damage'], 'refusal-key')
            ->assertStatus(422)
            ->assertJsonMissingPath('scan.id');

        $this->assertTrue($rival);
        $this->assertSame([$colleague->id], Scan::where('client_id', 'refusal-key')->pluck('user_id')->map(fn ($id) => (int) $id)->all());
    }

    /**
     * Insert a colleague's scan under $clientId right after the $nth query
     * matching $when.
     */
    private function raceClientId(User $colleague, string $clientId, \Closure $when, int $nth): void
    {
        $seen = 0;
        DB::listen(function (QueryExecuted $query) use ($colleague, $clientId, $when, $nth, &$seen): void {
            if ($when($query) && ++$seen === $nth) {
                $this->rivalScan($colleague, $clientId);
            }
        });
    }

    private function rivalScan(User $colleague, string $clientId): void
    {
        Scan::create([
            'organization_id' => $colleague->organization_id, 'user_id' => $colleague->id, 'client_id' => $clientId,
            'workflow' => 'adjust', 'action' => 'adjust', 'outcome' => Scan::APPLIED, 'message' => 'Colleague private message',
        ]);
    }

    public function test_opening_the_same_workflow_again_resumes_the_open_session(): void
    {
        $user = $this->workerFor('adjust');

        $this->assertSame($this->sessionId($user, 'adjust'), $this->sessionId($user, 'adjust'));
        $this->assertSame(1, ScanSession::count());
    }

    public function test_two_opens_at_once_share_one_session(): void
    {
        // A second device (or a double-submitted open) creates the session
        // between this request's "is one open?" lookup and its create.
        $user = $this->workerFor('adjust');
        $rival = null;
        DB::listen(function (QueryExecuted $query) use ($user, &$rival): void {
            if ($rival === null && str_starts_with(strtolower($query->sql), 'select') && str_contains($query->sql, 'scan_sessions')) {
                $rival = ScanSession::create([
                    'organization_id' => $user->organization_id, 'user_id' => $user->id,
                    'workflow' => 'adjust', 'status' => ScanSession::OPEN,
                ]);
            }
        });

        $opened = $this->sessionId($user, 'adjust');

        $this->assertNotNull($rival);
        $this->assertSame($rival->id, $opened, 'the request that lost the race resumes the winner');
        $this->assertSame(1, ScanSession::where('status', ScanSession::OPEN)->count());

        // A closed session frees the key: the next open starts a new one.
        $this->cancel($user, $opened)->assertOk();
        $this->assertNotSame($opened, $this->sessionId($user, 'adjust'));
    }
}
