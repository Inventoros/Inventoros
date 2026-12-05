<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Exports\ActivityLogExport;
use App\Exports\ExportFactory;
use App\Models\ActivityLog;
use App\Models\Auth\Organization;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Api\Concerns\BuildsApiFixtures;
use Tests\TestCase;

/**
 * Exports are read in chunks of 1000 rows with LIMIT/OFFSET. Rows that share
 * a created_at (an import, a bulk insert) need a unique tiebreak, or a row
 * can be skipped at one chunk boundary and repeated at the next.
 */
class ExportOrderingTest extends TestCase
{
    use BuildsApiFixtures, RefreshDatabase;

    private Organization $org;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->markInstalled();
        $this->org = $this->makeOrganization();
        $this->admin = $this->makeAdmin($this->org);
    }

    /** @return array<string, array{0: string}> */
    public static function types(): array
    {
        return ['orders' => ['orders'], 'products' => ['products'], 'users' => ['users'], 'activity log' => ['activity_logs']];
    }

    #[DataProvider('types')]
    public function test_rows_created_at_the_same_moment_have_one_order(string $type): void
    {
        $table = $type;
        for ($i = 1; $i <= 4; $i++) {
            match ($type) {
                'orders' => DB::table('orders')->insert([
                    'organization_id' => $this->org->id, 'order_number' => "TIE-{$i}", 'status' => 'pending',
                    'subtotal' => 1, 'tax' => 0, 'total' => 1, 'currency' => 'USD', 'order_date' => '2026-01-01 00:00:00',
                ]),
                'products' => $this->makeProduct($this->org, ['sku' => "TIE-{$i}"]),
                'users' => $this->makeMember($this->org),
                'activity_logs' => ActivityLog::create([
                    'organization_id' => $this->org->id, 'user_id' => $this->admin->id,
                    'action' => 'created', 'category' => 'product', 'description' => "Entry {$i}",
                    'subject_type' => 'product', 'subject_id' => $i,
                ]),
            };
        }
        DB::table($table)->where('organization_id', $this->org->id)->update(['created_at' => '2026-01-01 00:00:00']);

        $query = $type === 'activity_logs'
            ? (new ActivityLogExport($this->org->id))->query()
            : ExportFactory::make($type, $this->org->id)->query();

        // SQLite may happen to return ties in id order without being asked.
        $this->assertSame('id', last($query->getQuery()->orders)['column']);

        $expected = DB::table($table)->where('organization_id', $this->org->id)->orderByDesc('id')->pluck('id')->all();
        $this->assertGreaterThanOrEqual(4, count($expected));

        // As the export reads it: page by page.
        $read = [];
        for ($page = 0; $page < count($expected); $page++) {
            $read = [...$read, ...(clone $query)->offset($page)->limit(1)->pluck('id')->all()];
        }

        $this->assertSame($expected, $read);
    }
}
