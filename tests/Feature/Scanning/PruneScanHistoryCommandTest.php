<?php

declare(strict_types=1);

namespace Tests\Feature\Scanning;

use App\Domains\Scanning\Models\Scan;
use App\Domains\Scanning\Models\ScanSession;
use App\Domains\Scanning\Models\ScanSessionLine;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Scanning\Concerns\StationWorld;
use Tests\TestCase;

final class PruneScanHistoryCommandTest extends TestCase
{
    use RefreshDatabase;
    use StationWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWorld();
    }

    public function test_scans_older_than_the_default_window_are_deleted(): void
    {
        [$oldSession, $oldScan] = $this->history(181, ScanSession::COMPLETED);
        [$recentSession, $recentScan] = $this->history(179, ScanSession::CANCELLED);

        $this->artisan('scan:prune-history')->assertSuccessful();

        $this->assertDatabaseMissing('scans', ['id' => $oldScan->id]);
        $this->assertDatabaseMissing('scan_sessions', ['id' => $oldSession->id]);
        $this->assertDatabaseMissing('scan_session_lines', ['scan_session_id' => $oldSession->id]);

        $this->assertDatabaseHas('scans', ['id' => $recentScan->id]);
        $this->assertDatabaseHas('scan_sessions', ['id' => $recentSession->id]);
        $this->assertDatabaseHas('scan_session_lines', ['scan_session_id' => $recentSession->id]);
    }

    public function test_the_window_can_be_shortened(): void
    {
        [$session, $scan] = $this->history(31, ScanSession::COMPLETED);
        [$keptSession, $keptScan] = $this->history(29, ScanSession::COMPLETED);

        $this->artisan('scan:prune-history', ['--days' => 30])->assertSuccessful();

        $this->assertDatabaseMissing('scans', ['id' => $scan->id]);
        $this->assertDatabaseMissing('scan_sessions', ['id' => $session->id]);
        $this->assertDatabaseHas('scans', ['id' => $keptScan->id]);
        $this->assertDatabaseHas('scan_sessions', ['id' => $keptSession->id]);
    }

    public function test_open_sessions_and_their_scans_are_never_deleted(): void
    {
        [$session, $scan] = $this->history(400, ScanSession::OPEN);

        $this->artisan('scan:prune-history', ['--days' => 1])->assertSuccessful();

        $this->assertDatabaseHas('scan_sessions', ['id' => $session->id]);
        $this->assertDatabaseHas('scans', ['id' => $scan->id]);
        $this->assertDatabaseHas('scan_session_lines', ['scan_session_id' => $session->id]);
    }

    public function test_a_window_below_one_day_is_refused(): void
    {
        [, $scan] = $this->history(5, ScanSession::COMPLETED);

        $this->artisan('scan:prune-history', ['--days' => 0])->assertFailed();

        $this->assertDatabaseHas('scans', ['id' => $scan->id]);
    }

    public function test_the_cleanup_runs_daily(): void
    {
        $event = collect(app(Schedule::class)->events())
            ->first(fn ($event) => str_contains((string) $event->command, 'scan:prune-history'));

        $this->assertNotNull($event, 'scan:prune-history is not scheduled.');
        $this->assertSame('20 4 * * *', $event->expression);
    }

    /**
     * A session with one line and one scan, all last touched $days ago.
     *
     * @return array{0: ScanSession, 1: Scan}
     */
    private function history(int $days, string $status): array
    {
        $session = ScanSession::create([
            'organization_id' => $this->organization->id,
            'user_id' => $this->admin->id,
            'workflow' => 'move',
            'status' => $status,
        ]);

        $line = ScanSessionLine::create([
            'organization_id' => $this->organization->id,
            'scan_session_id' => $session->id,
            'line_key' => 'p'.$this->bolt->id,
            'product_id' => $this->bolt->id,
            'expected' => 0,
            'quantity' => 1,
        ]);

        $scan = Scan::create([
            'organization_id' => $this->organization->id,
            'scan_session_id' => $session->id,
            'user_id' => $this->admin->id,
            'client_id' => bin2hex(random_bytes(8)),
            'workflow' => 'move',
            'action' => 'move',
            'outcome' => Scan::APPLIED,
            'quantity' => 1,
            'message' => 'Moved',
        ]);

        $at = now()->subDays($days);
        foreach ([$session, $line, $scan] as $model) {
            $model->newQuery()->whereKey($model->getKey())->update(['created_at' => $at, 'updated_at' => $at]);
        }

        return [$session, $scan];
    }
}
