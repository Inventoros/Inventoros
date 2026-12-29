<?php

declare(strict_types=1);

namespace Tests\Feature\Scanning;

use App\Domains\Catalog\Models\Product;
use App\Domains\Organizations\Enums\Permission;
use App\Domains\Organizations\Models\Role;
use App\Domains\Platform\Models\ActivityLog;
use App\Domains\Scanning\Models\Scan;
use App\Domains\Scanning\Models\ScanSession;
use App\Domains\Scanning\Models\ScanSessionUnit;
use App\Domains\Stock\Models\ProductSerial;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\Feature\Scanning\Concerns\StationWorld;
use Tests\TestCase;

/**
 * A user with verify_without_serial can verify a unit of a serial-tracked
 * product whose serial label cannot be read: the refused plain barcode is
 * sent again with serial_unreadable, under a new client id, and is recorded
 * at product level and written to the activity log.
 */
final class VerifySerialUnreadableTest extends TestCase
{
    use RefreshDatabase;
    use StationWorld;

    private const MIGRATION = 'migrations/2026_12_28_000005_grant_verify_without_serial_permission.php';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWorld();
    }

    public function test_a_permitted_user_verifies_the_refused_unit_without_its_serial(): void
    {
        [$product] = $this->serialProduct('CAM', 3);
        $order = $this->order([[$product, 2]]);
        $user = $this->workerFor('verify', ['verify_without_serial']);
        $session = $this->sessionId($user, 'verify', 'order', $order->id);
        $plain = ['product_id' => $product->id, 'quantity' => 1];

        $this->scan($user, $session, $plain, 'plain-1')
            ->assertStatus(422)
            ->assertJsonPath('scan.refusal_code', 'serial_required');

        // The refused scan's client id keeps its first answer, flag or not.
        $this->scan($user, $session, $plain + ['serial_unreadable' => true], 'plain-1')
            ->assertStatus(422)
            ->assertJsonPath('duplicate', true)
            ->assertJsonPath('scan.refusal_code', 'serial_required')
            ->assertJsonPath('session.lines.0.quantity', 0);

        $this->scan($user, $session, $plain + ['serial_unreadable' => true], 'unreadable-1')
            ->assertOk()
            ->assertJsonPath('duplicate', false)
            ->assertJsonPath('scan.outcome', 'recorded')
            ->assertJsonPath('scan.message', 'CAM verified without its serial (unreadable).')
            ->assertJsonMissingPath('scan.refusal_code')
            ->assertJsonPath('session.lines.0.quantity', 1);

        // Recorded at product level: no serial is attached to the line.
        $this->assertSame(0, ScanSessionUnit::count());

        $log = ActivityLog::where('action', 'serial_unreadable')->sole();
        $this->assertSame($user->id, (int) $log->user_id);
        $this->assertSame($this->organization->id, (int) $log->organization_id);
        $this->assertSame((new ScanSession)->getMorphClass(), $log->subject_type);
        $this->assertSame($session, (int) $log->subject_id);
        $this->assertStringContainsString('CAM', $log->description);
        $this->assertStringContainsString('#'.$session, $log->description);
        $this->assertStringContainsString($order->order_number, $log->description);
        $this->assertEqualsCanonicalizing([
            'scan_id' => Scan::where('client_id', 'unreadable-1')->value('id'),
            'scan_session_id' => $session,
            'document' => $order->order_number,
            'product_id' => $product->id,
            'product' => 'CAM',
            'quantity' => 1,
        ], $log->properties);
    }

    public function test_a_second_unit_can_be_verified_the_same_way_and_the_session_matches(): void
    {
        [$product] = $this->serialProduct('CAM', 3);
        $order = $this->order([[$product, 2]]);
        $user = $this->workerFor('verify', ['verify_without_serial']);
        $session = $this->sessionId($user, 'verify', 'order', $order->id);

        foreach (['u-1', 'u-2'] as $clientId) {
            $this->scan($user, $session, ['product_id' => $product->id, 'quantity' => 1, 'serial_unreadable' => true], $clientId)->assertOk();
        }

        $this->assertSame(2, ActivityLog::where('action', 'serial_unreadable')->count());
        $this->complete($user, $session)->assertOk()->assertJsonPath('session.summary.result', 'match');
    }

    public function test_the_summary_counts_units_verified_without_their_serial(): void
    {
        [$product, $serials] = $this->serialProduct('CAM', 4);
        $order = $this->order([[$product, 3], [$this->bolt, 1]]);
        $user = $this->workerFor('verify', ['verify_without_serial']);
        $session = $this->sessionId($user, 'verify', 'order', $order->id);
        $unreadable = ['product_id' => $product->id, 'quantity' => 1, 'serial_unreadable' => true];

        $this->scan($user, $session, $unreadable, 'u-1')->assertOk();
        $undone = (int) $this->scan($user, $session, $unreadable, 'u-2')->assertOk()->json('scan.id');
        $this->undo($user, $undone)->assertOk();
        $this->scan($user, $session, $unreadable, 'u-3')->assertOk();
        $this->scan($user, $session, ['product_id' => $product->id, 'serial_id' => $serials[0]->id, 'quantity' => 1])->assertOk();
        $this->scan($user, $session, ['product_id' => $this->bolt->id, 'quantity' => 1])->assertOk();

        // Still a match, but the summary says which units were taken on trust.
        $this->complete($user, $session)
            ->assertOk()
            ->assertJsonPath('session.summary.result', 'match')
            ->assertJsonPath('session.summary.without_serial', [['label' => 'CAM Serial CAM', 'count' => 2]]);
    }

    public function test_the_summary_lists_nothing_when_every_serial_was_scanned(): void
    {
        [$product, $serials] = $this->serialProduct('CAM', 2);
        $order = $this->order([[$product, 1]]);
        $user = $this->workerFor('verify', ['verify_without_serial']);
        $session = $this->sessionId($user, 'verify', 'order', $order->id);

        $this->scan($user, $session, ['product_id' => $product->id, 'serial_id' => $serials[0]->id, 'quantity' => 1])->assertOk();

        $this->complete($user, $session)
            ->assertOk()
            ->assertJsonPath('session.summary.result', 'match')
            ->assertJsonPath('session.summary.without_serial', []);
    }

    public function test_the_override_covers_one_unit_at_a_time(): void
    {
        [$product] = $this->serialProduct('CAM', 3);
        $order = $this->order([[$product, 3]]);
        $user = $this->workerFor('verify', ['verify_without_serial']);
        $session = $this->sessionId($user, 'verify', 'order', $order->id);

        $this->scan($user, $session, ['product_id' => $product->id, 'quantity' => 2, 'serial_unreadable' => true], 'unreadable-2')
            ->assertStatus(422)
            ->assertJsonPath('scan.outcome', 'refused')
            ->assertJsonPath('scan.message', 'Scan serials one at a time.')
            ->assertJsonPath('session.lines.0.quantity', 0);

        $this->assertSame(0, ScanSessionUnit::count());
        $this->assertFalse(ActivityLog::where('action', 'serial_unreadable')->exists());

        $this->scan($user, $session, ['product_id' => $product->id, 'quantity' => 1, 'serial_unreadable' => true], 'unreadable-1')
            ->assertOk()
            ->assertJsonPath('scan.message', 'CAM verified without its serial (unreadable).')
            ->assertJsonPath('session.lines.0.quantity', 1);
        $this->assertSame(1, ActivityLog::where('action', 'serial_unreadable')->count());
    }

    public function test_without_the_permission_the_flag_is_refused(): void
    {
        [$product] = $this->serialProduct('CAM', 3);
        $order = $this->order([[$product, 1]]);
        $user = $this->workerFor('verify');
        $session = $this->sessionId($user, 'verify', 'order', $order->id);

        $this->scan($user, $session, ['product_id' => $product->id, 'quantity' => 1, 'serial_unreadable' => true])
            ->assertStatus(422)
            ->assertJsonPath('scan.outcome', 'refused')
            ->assertJsonPath('scan.message', 'You may not verify without the serial.')
            ->assertJsonPath('session.lines.0.quantity', 0);

        $this->assertFalse(ActivityLog::where('action', 'serial_unreadable')->exists());
    }

    public function test_the_flag_is_ignored_when_the_product_does_not_require_the_serial(): void
    {
        [$optional] = $this->serialProduct('CAM', 3, 'optional');
        $order = $this->order([[$optional, 2], [$this->bolt, 1]]);
        $user = $this->workerFor('verify');
        $session = $this->sessionId($user, 'verify', 'order', $order->id);

        // Even without the permission: nothing is overridden.
        $this->scan($user, $session, ['product_id' => $optional->id, 'quantity' => 1, 'serial_unreadable' => true])
            ->assertOk()
            ->assertJsonPath('scan.outcome', 'recorded')
            ->assertJsonPath('scan.message', 'CAM: 1 of 2.');
        $this->scan($user, $session, ['product_id' => $this->bolt->id, 'quantity' => 1, 'serial_unreadable' => true])
            ->assertOk()
            ->assertJsonPath('scan.message', 'BOLT-1: 1 of 1.');

        $this->assertFalse(ActivityLog::where('action', 'serial_unreadable')->exists());
    }

    public function test_a_scanned_serial_wins_over_the_flag(): void
    {
        [$product, $serials] = $this->serialProduct('CAM', 2);
        $order = $this->order([[$product, 1]]);
        $user = $this->workerFor('verify', ['verify_without_serial']);
        $session = $this->sessionId($user, 'verify', 'order', $order->id);

        $this->scan($user, $session, ['product_id' => $product->id, 'serial_id' => $serials[0]->id, 'quantity' => 1, 'serial_unreadable' => true])
            ->assertOk()
            ->assertJsonPath('scan.message', 'CAM: 1 of 1.');

        $this->assertSame(1, ScanSessionUnit::count());
        $this->assertFalse(ActivityLog::where('action', 'serial_unreadable')->exists());
    }

    public function test_the_override_scan_can_be_undone(): void
    {
        [$product] = $this->serialProduct('CAM', 2);
        $order = $this->order([[$product, 1]]);
        $user = $this->workerFor('verify', ['verify_without_serial']);
        $session = $this->sessionId($user, 'verify', 'order', $order->id);

        $scanId = $this->scan($user, $session, ['product_id' => $product->id, 'quantity' => 1, 'serial_unreadable' => true])
            ->assertOk()
            ->json('scan.id');

        $this->undo($user, $scanId)
            ->assertOk()
            ->assertJsonPath('session.lines.0.quantity', 0);
        $this->assertNotNull(Scan::find($scanId)->undone_at);

        // The unit can be verified again afterwards.
        $this->scan($user, $session, ['product_id' => $product->id, 'quantity' => 1, 'serial_unreadable' => true])
            ->assertOk()
            ->assertJsonPath('session.lines.0.quantity', 1);
    }

    public function test_undoing_the_override_writes_its_own_entry_and_keeps_the_original(): void
    {
        [$product] = $this->serialProduct('CAM', 2);
        $order = $this->order([[$product, 1]]);
        $worker = $this->workerFor('verify', ['verify_without_serial']);
        $session = $this->sessionId($worker, 'verify', 'order', $order->id);

        $scanId = (int) $this->scan($worker, $session, ['product_id' => $product->id, 'quantity' => 1, 'serial_unreadable' => true], 'unreadable-1')
            ->assertOk()
            ->json('scan.id');
        $original = ActivityLog::where('action', 'serial_unreadable')->sole();
        $before = $original->only(['description', 'properties', 'user_id', 'created_at']);

        // An admin undoes the worker's override.
        $admin = $this->admin;
        $undoId = (int) $this->undo($admin, $scanId)->assertOk()->json('scan.id');

        $entry = ActivityLog::where('action', 'serial_unreadable_undone')->sole();
        $this->assertSame($admin->id, (int) $entry->user_id);
        $this->assertSame($this->organization->id, (int) $entry->organization_id);
        $this->assertSame((new ScanSession)->getMorphClass(), $entry->subject_type);
        $this->assertSame($session, (int) $entry->subject_id);
        $this->assertStringContainsString('CAM', $entry->description);
        $this->assertStringContainsString('#'.$scanId, $entry->description);
        $this->assertStringContainsString($order->order_number, $entry->description);
        $this->assertEqualsCanonicalizing([
            'scan_id' => $undoId,
            'undo_of_scan_id' => $scanId,
            'reverses_activity_id' => $original->id,
            'overridden_by' => $worker->id,
            'scan_session_id' => $session,
            'document' => $order->order_number,
            'product_id' => $product->id,
            'product' => 'CAM',
            'quantity' => 1,
        ], $entry->properties);

        // The override's own entry is left exactly as it was.
        $this->assertEquals($before, $original->fresh()->only(['description', 'properties', 'user_id', 'created_at']));
    }

    public function test_undoing_a_scan_verified_by_its_serial_writes_no_override_entry(): void
    {
        [$product, $serials] = $this->serialProduct('CAM', 2);
        $order = $this->order([[$product, 1]]);
        $user = $this->workerFor('verify');
        $session = $this->sessionId($user, 'verify', 'order', $order->id);

        $scanId = (int) $this->scan($user, $session, ['product_id' => $product->id, 'quantity' => 1, 'serial_id' => $serials[0]->id])
            ->assertOk()
            ->json('scan.id');
        $this->undo($user, $scanId)->assertOk();

        $this->assertFalse(ActivityLog::where('action', 'like', 'serial_unreadable%')->exists());
    }

    public function test_a_repeated_undo_writes_the_entry_once(): void
    {
        [$product] = $this->serialProduct('CAM', 2);
        $order = $this->order([[$product, 1]]);
        $user = $this->workerFor('verify', ['verify_without_serial']);
        $session = $this->sessionId($user, 'verify', 'order', $order->id);

        $scanId = (int) $this->scan($user, $session, ['product_id' => $product->id, 'quantity' => 1, 'serial_unreadable' => true])
            ->assertOk()
            ->json('scan.id');
        $this->undo($user, $scanId, 'undo-1')->assertOk();
        $this->undo($user, $scanId, 'undo-1')->assertOk()->assertJsonPath('duplicate', true);
        $this->undo($user, $scanId, 'undo-2')->assertStatus(422);

        $this->assertSame(1, ActivityLog::where('action', 'serial_unreadable_undone')->count());
    }

    public function test_the_station_tells_the_page_who_may_verify_without_the_serial(): void
    {
        $this->actingAs($this->workerFor('verify'))
            ->get(route('scan.station'))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('canVerifyWithoutSerial', false));

        $this->actingAs($this->workerFor('verify', ['verify_without_serial']))
            ->get(route('scan.station'))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('canVerifyWithoutSerial', true));

        $this->actingAs($this->admin)
            ->get(route('scan.station'))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('canVerifyWithoutSerial', true));
    }

    public function test_the_permission_is_in_the_catalog_and_the_built_in_roles(): void
    {
        $this->assertSame('Inventory Management', Permission::VERIFY_WITHOUT_SERIAL->category());
        $this->assertSame('Verify Without Serial', Permission::VERIFY_WITHOUT_SERIAL->label());
        $this->assertContains('verify_without_serial', Permission::values());

        $this->seed(RoleSeeder::class);
        $this->assertContains('verify_without_serial', Role::systemBySlug('system-administrator')->permissions);
        $this->assertContains('verify_without_serial', Role::systemBySlug('system-manager')->permissions);
        $this->assertNotContains('verify_without_serial', Role::systemBySlug('system-member')->permissions);

        $this->assertTrue($this->makeUser($this->organization, 'manager')->hasPermission(Permission::VERIFY_WITHOUT_SERIAL));
        $this->assertFalse($this->makeUser($this->organization, 'member')->hasPermission(Permission::VERIFY_WITHOUT_SERIAL));
    }

    public function test_the_migration_grants_it_to_the_existing_administrator_and_manager_roles(): void
    {
        $this->seed(RoleSeeder::class);
        $administrator = Role::systemBySlug('system-administrator');
        $manager = Role::systemBySlug('system-manager');
        $member = Role::systemBySlug('system-member');
        $administrator->update(['permissions' => ['view_orders']]);
        $manager->update(['permissions' => ['view_orders']]);
        $custom = Role::create([
            'slug' => 'system-manager-copy', 'name' => 'Local manager', 'is_system' => false,
            'organization_id' => $this->organization->id, 'permissions' => ['view_orders'],
        ]);

        $migration = require database_path(self::MIGRATION);
        $migration->up();
        $migration->up(); // idempotent

        $this->assertSame(['view_orders', 'verify_without_serial'], $administrator->fresh()->permissions);
        $this->assertSame(['view_orders', 'verify_without_serial'], $manager->fresh()->permissions);
        $this->assertSame($member->permissions, $member->fresh()->permissions);
        $this->assertSame(['view_orders'], $custom->fresh()->permissions);

        $migration->down();
        $this->assertSame(['view_orders'], $administrator->fresh()->permissions);
        $this->assertSame(['view_orders'], $manager->fresh()->permissions);
    }

    public function test_the_migration_leaves_an_organization_role_with_a_system_slug_alone(): void
    {
        Role::whereIn('slug', ['system-administrator', 'system-manager'])->delete();
        $local = Role::create([
            'slug' => 'system-manager', 'name' => 'Local manager', 'is_system' => false,
            'organization_id' => $this->organization->id, 'permissions' => ['view_orders'],
        ]);

        $migration = require database_path(self::MIGRATION);
        $migration->up();

        $this->assertSame(['view_orders'], $local->fresh()->permissions);
    }

    /**
     * @return array{0: Product, 1: list<ProductSerial>}
     */
    private function serialProduct(string $sku, int $count, ?string $verifySerialScan = null): array
    {
        $product = $this->product($sku, 'Serial '.$sku, $count, $this->binA);
        $product->forceFill(['tracking_type' => 'serial', 'verify_serial_scan' => $verifySerialScan])->save();

        $serials = [];
        for ($i = 1; $i <= $count; $i++) {
            $serials[] = ProductSerial::create([
                'organization_id' => $this->organization->id,
                'product_id' => $product->id,
                'serial_number' => "{$sku}-{$i}",
                'status' => ProductSerial::STATUS_AVAILABLE,
            ]);
        }

        return [$product->fresh(), $serials];
    }
}
