<?php

declare(strict_types=1);

namespace Tests\Feature\Scanning;

use App\Domains\Organizations\Models\Organization;
use App\Domains\Scanning\Models\Scan;
use App\Domains\Scanning\Models\ScanSession;
use App\Domains\Scanning\Models\ScanSessionLine;
use App\Domains\Scanning\Support\StationPermissions;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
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
}
