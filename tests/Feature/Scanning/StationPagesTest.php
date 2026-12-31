<?php

declare(strict_types=1);

namespace Tests\Feature\Scanning;

use App\Domains\Organizations\Models\User;
use App\Domains\Scanning\Models\Scan;
use App\Domains\Scanning\Models\ScanSession;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Scanning\Concerns\StationWorld;
use Tests\TestCase;

final class StationPagesTest extends TestCase
{
    use RefreshDatabase;
    use StationWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWorld();
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function pages(): array
    {
        return [
            'station' => ['scan.station', 'Scanning/Station'],
            'command sheet' => ['scan.commands', 'Scanning/CommandSheet'],
            'history' => ['scan.history', 'Scanning/History'],
        ];
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function routes(): array
    {
        return array_map(fn (array $page) => [$page[0]], self::pages());
    }

    #[DataProvider('pages')]
    public function test_each_page_renders_for_a_user_who_may_view_products(string $route, string $component): void
    {
        $this->actingAs($this->worker(['view_products']))
            ->get(route($route))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->component($component));
    }

    #[DataProvider('routes')]
    public function test_each_page_is_forbidden_without_view_products(string $route): void
    {
        $this->actingAs($this->worker(['view_orders', 'manage_stock']))
            ->get(route($route))
            ->assertForbidden();
    }

    public function test_the_station_lists_only_the_workflows_the_user_may_run(): void
    {
        $this->actingAs($this->worker(['view_products', 'transfer_stock']))
            ->get(route('scan.station'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Scanning/Station')
                ->where('workflows', ['identify', 'locate', 'move'])
                ->where('canReceiveBlind', false)
                ->where('canReceivePo', false)
                ->where('reasons', ['manual', 'recount', 'damage', 'loss', 'return', 'correction'])
                ->where('urls.resolve', route('scan.resolve'))
                ->where('urls.sessions', route('scan.sessions.store'))
                ->where('urls.commands', route('scan.commands'))
                ->where('urls.history', route('scan.history')));

        $this->actingAs($this->worker(['view_products', 'manage_stock', 'receive_purchase_orders', 'view_orders', 'create_shipments']))
            ->get(route('scan.station'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('workflows', ['identify', 'locate', 'receive', 'adjust', 'pick', 'verify'])
                ->where('canReceiveBlind', true)
                ->where('canReceivePo', true));

        $this->actingAs($this->admin)
            ->get(route('scan.station'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('workflows', ['identify', 'locate', 'receive', 'move', 'adjust', 'pick', 'verify', 'count']));
    }

    public function test_the_command_sheet_draws_every_command_as_a_barcode(): void
    {
        $this->actingAs($this->worker(['view_products']))
            ->get(route('scan.commands'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Scanning/CommandSheet')
                ->has('groups.actions', 6)
                ->has('groups.quantities', 12)
                ->has('groups.modes', 8)
                ->has('groups.verify', 1)
                ->where('groups.verify.0.code', 'CMD:UNREADABLE')
                ->where('groups.actions.0.code', 'CMD:CONFIRM')
                ->where('groups.actions.0.image', fn (string $image) => str_starts_with($image, 'data:image/svg+xml;base64,'))
                ->where('stationUrl', route('scan.station')));
    }

    public function test_history_shows_a_member_their_own_scans_and_an_admin_everyones(): void
    {
        $alice = $this->worker(['view_products']);
        $bob = $this->worker(['view_products']);
        $this->historyScan($alice, 'move', 'Moved by Alice');
        $this->historyScan($bob, 'adjust', 'Adjusted by Bob');

        $other = $this->makeOrganization('Other');
        $stranger = $this->makeUser($other, 'admin');
        $this->historyScan($stranger, 'move', 'Elsewhere');

        $this->actingAs($alice)
            ->get(route('scan.history'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Scanning/History')
                ->where('allUsers', false)
                ->has('scans', 1)
                ->where('scans.0.message', 'Moved by Alice'));

        $this->actingAs($this->admin)
            ->get(route('scan.history'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('allUsers', true)
                ->has('scans', 2)
                ->where('scans.0.message', 'Adjusted by Bob')
                ->where('scans.0.user', $bob->name));

        $this->actingAs($this->admin)
            ->get(route('scan.history', ['workflow' => 'move']))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('workflow', 'move')
                ->has('scans', 1)
                ->where('scans.0.message', 'Moved by Alice'));

        // An unknown workflow filter is ignored rather than trusted.
        $this->actingAs($this->admin)
            ->get(route('scan.history', ['workflow' => 'nonsense']))
            ->assertInertia(fn (AssertableInertia $page) => $page->has('scans', 2));
    }

    public function test_a_workflow_filter_sent_as_a_list_is_ignored_rather_than_failing(): void
    {
        $alice = $this->worker(['view_products']);
        $this->historyScan($alice, 'move', 'Moved by Alice');

        $this->actingAs($alice)
            ->get(route('scan.history').'?workflow[]=move')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('workflow', '')
                ->has('scans', 1));
    }

    public function test_history_lists_open_sessions_with_a_cancel_link_only_for_an_admin(): void
    {
        $alice = $this->worker(['view_products']);
        $open = ScanSession::create([
            'organization_id' => $alice->organization_id, 'user_id' => $alice->id, 'workflow' => 'pick',
            'status' => ScanSession::OPEN, 'reference_type' => 'order', 'reference_id' => 1, 'reference_label' => 'SO-1',
        ]);
        ScanSession::create([
            'organization_id' => $alice->organization_id, 'user_id' => $alice->id, 'workflow' => 'move', 'status' => ScanSession::COMPLETED,
        ]);
        $other = $this->makeOrganization('Other');
        ScanSession::create([
            'organization_id' => $other->id, 'user_id' => $this->makeUser($other, 'admin')->id, 'workflow' => 'pick', 'status' => ScanSession::OPEN,
        ]);

        $this->actingAs($alice)
            ->get(route('scan.history'))
            ->assertInertia(fn (AssertableInertia $page) => $page->has('openSessions', 0));

        $this->actingAs($this->admin)
            ->get(route('scan.history'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('openSessions', 1)
                ->where('openSessions.0.id', $open->id)
                ->where('openSessions.0.user', $alice->name)
                ->where('openSessions.0.reference', 'SO-1')
                ->where('openSessions.0.cancel_url', route('scan.sessions.cancel', $open->id)));
    }

    private function historyScan(User $user, string $workflow, string $message): Scan
    {
        $session = ScanSession::create([
            'organization_id' => $user->organization_id,
            'user_id' => $user->id,
            'workflow' => $workflow,
            'status' => ScanSession::COMPLETED,
        ]);

        return Scan::create([
            'organization_id' => $user->organization_id,
            'scan_session_id' => $session->id,
            'user_id' => $user->id,
            'client_id' => bin2hex(random_bytes(8)),
            'workflow' => $workflow,
            'action' => $workflow,
            'outcome' => Scan::APPLIED,
            'quantity' => 1,
            'message' => $message,
        ]);
    }
}
