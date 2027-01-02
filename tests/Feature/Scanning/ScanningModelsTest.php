<?php

declare(strict_types=1);

namespace Tests\Feature\Scanning;

use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\User;
use App\Domains\Scanning\Models\Scan;
use App\Domains\Scanning\Models\ScanSession;
use App\Domains\Scanning\Models\ScanSessionLine;
use App\Domains\Scanning\Support\StationPermissions;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

final class ScanningModelsTest extends TestCase
{
    use RefreshDatabase;

    private function openSession(Organization $org): ScanSession
    {
        return ScanSession::create(['organization_id' => $org->id, 'workflow' => 'identify', 'status' => ScanSession::OPEN]);
    }

    public function test_sessions_are_scoped_to_organization(): void
    {
        $orgA = Organization::factory()->create();
        $orgB = Organization::factory()->create();
        $mine = $this->openSession($orgA);
        $this->openSession($orgB);

        $found = ScanSession::forOrganization($orgA->id)->get();

        $this->assertCount(1, $found);
        $this->assertSame($mine->id, $found->first()->id);
        $this->assertTrue($mine->isOpen());
    }

    public function test_scan_client_id_is_unique_per_organization(): void
    {
        $orgA = Organization::factory()->create();
        $orgB = Organization::factory()->create();
        $attrs = ['workflow' => 'identify', 'action' => 'lookup', 'outcome' => Scan::LOOKUP, 'client_id' => 'abc'];

        Scan::create($attrs + ['organization_id' => $orgA->id]);
        Scan::create($attrs + ['organization_id' => $orgB->id]);

        $this->expectException(UniqueConstraintViolationException::class);
        Scan::create($attrs + ['organization_id' => $orgA->id]);
    }

    public function test_session_line_key_is_unique_per_session_and_relations_work(): void
    {
        $org = Organization::factory()->create();
        $session = $this->openSession($org);
        ScanSessionLine::create(['organization_id' => $org->id, 'scan_session_id' => $session->id, 'line_key' => 'l1', 'expected' => 3]);
        Scan::create(['organization_id' => $org->id, 'scan_session_id' => $session->id, 'workflow' => 'identify', 'action' => 'lookup', 'outcome' => Scan::LOOKUP]);

        $this->assertCount(1, $session->lines);
        $this->assertCount(1, $session->scans);
        $this->assertSame($session->id, $session->scans->first()->session->id);

        $this->expectException(UniqueConstraintViolationException::class);
        ScanSessionLine::create(['organization_id' => $org->id, 'scan_session_id' => $session->id, 'line_key' => 'l1']);
    }

    public function test_workflow_permission_map_uses_core_permissions(): void
    {
        $this->assertSame(['view_orders', 'create_shipments'], StationPermissions::WORKFLOWS['pick']);
        $this->assertSame(['manage_stock_audits'], StationPermissions::WORKFLOWS['count']);
        $this->assertCount(8, StationPermissions::WORKFLOWS);
    }

    public function test_the_open_key_migration_keys_the_newest_duplicate_and_reverses_and_reruns(): void
    {
        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            // Its DDL commits the test's transaction, so the seeded rows would
            // outlive the test. SQLite and PostgreSQL run it.
            $this->markTestSkipped('MySQL cannot roll back DDL.');
        }

        $migration = require base_path('database/migrations/2026_12_31_600001_add_open_key_to_scan_sessions.php');
        $org = Organization::factory()->create();
        $user = User::factory()->forOrganization($org->id)->create();

        // The schema before the migration, with what an install may hold:
        // two open sessions for the same document (the race it closes), one
        // for another document, and a closed one.
        $migration->down();
        $this->assertFalse(Schema::hasColumn('scan_sessions', 'open_key'));
        $row = fn (string $status, ?int $referenceId) => DB::table('scan_sessions')->insertGetId([
            'organization_id' => $org->id, 'user_id' => $user->id, 'workflow' => 'verify', 'status' => $status,
            'reference_type' => 'order', 'reference_id' => $referenceId, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $older = $row(ScanSession::OPEN, 7);
        $newer = $row(ScanSession::OPEN, 7);
        $other = $row(ScanSession::OPEN, 8);
        $closed = $row(ScanSession::COMPLETED, 7);

        $migration->up();
        // A second run (an install that added it by hand) does not fail.
        $migration->up();

        $keys = DB::table('scan_sessions')->pluck('open_key', 'id');
        $this->assertSame("{$user->id}|verify|order|7", $keys[$newer], 'the newest is the one the station resumes');
        $this->assertNull($keys[$older]);
        $this->assertSame("{$user->id}|verify|order|8", $keys[$other]);
        $this->assertNull($keys[$closed]);
        $this->assertTrue(Schema::hasIndex('scan_sessions', 'scan_sessions_org_open_key_uq'));

        // The older duplicate can still be saved while open (a tab left on it
        // scans or is cancelled), keeping no key, and closes normally.
        $stale = ScanSession::query()->findOrFail($older);
        $stale->touch();
        $this->assertNull($stale->refresh()->open_key);
        $stale->update(['status' => ScanSession::CANCELLED]);
        $this->assertNull($stale->refresh()->open_key);

        $this->expectException(UniqueConstraintViolationException::class);
        ScanSession::create([
            'organization_id' => $org->id, 'user_id' => $user->id, 'workflow' => 'verify', 'status' => ScanSession::OPEN,
            'reference_type' => 'order', 'reference_id' => 7,
        ]);
    }
}
