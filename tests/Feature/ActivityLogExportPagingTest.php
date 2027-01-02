<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\Auth\Organization;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Tests\Feature\Api\Concerns\BuildsApiFixtures;
use Tests\TestCase;

/**
 * The activity log export continues each page after the last entry it read,
 * so entries written while it runs cannot make it repeat or miss another.
 */
class ActivityLogExportPagingTest extends TestCase
{
    use BuildsApiFixtures, RefreshDatabase;

    private const PAGE = 3;

    private Organization $organization;

    private User $admin;

    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();

        config(['excel.exports.chunk_size' => self::PAGE]);
        $this->markInstalled();
        $this->organization = $this->makeOrganization();
        $this->admin = $this->makeAdmin($this->organization);

        // Seven entries (two and a bit pages), several written at the same moment.
        foreach (['01', '01', '01', '01', '02', '03', '03'] as $day) {
            $this->insert("2026-01-{$day} 00:00:00");
        }
    }

    /** @return array<string, array{0: string}> */
    public static function formats(): array
    {
        return ['csv' => ['csv'], 'xlsx' => ['xlsx']];
    }

    #[DataProvider('formats')]
    public function test_entries_written_during_an_export_repeat_and_drop_nothing(string $format): void
    {
        $before = $this->descriptions();
        $retrieved = 0;

        // At the end of every page: one entry newer than everything read, one
        // among what is left.
        ActivityLog::retrieved(function () use (&$retrieved): void {
            if (++$retrieved % self::PAGE === 0 && $retrieved <= 3 * self::PAGE) {
                $this->insert('2026-02-01 00:00:00');
                $this->insert('2026-01-01 00:00:00');
            }
        });

        $read = $this->export($format);

        $this->assertSame(array_unique($read), $read, 'An entry was exported twice.');
        $this->assertSame($before, array_values(array_intersect($read, $before)));
    }

    #[DataProvider('formats')]
    public function test_the_entries_come_newest_first(string $format): void
    {
        $this->assertSame($this->descriptions(), $this->export($format));
    }

    private function insert(string $createdAt): void
    {
        $n = ++$this->sequence;
        $log = ActivityLog::create([
            'organization_id' => $this->organization->id,
            'user_id' => $this->admin->id,
            'action' => 'updated',
            'description' => "Entry {$n}",
            'subject_type' => 'App\\Models\\Inventory\\Product',
            'subject_id' => $n,
        ]);
        DB::table('activity_logs')->where('id', $log->id)->update(['created_at' => $createdAt]);
    }

    /**
     * The seeded entries' descriptions, newest first, read in one go.
     *
     * @return array<int, string>
     */
    private function descriptions(): array
    {
        return DB::table('activity_logs')->where('description', 'like', 'Entry %')
            ->orderByDesc('created_at')->orderByDesc('id')->pluck('description')->all();
    }

    /**
     * The description column of the downloaded file, headings left out.
     *
     * @return array<int, string>
     */
    private function export(string $format): array
    {
        $response = $this->actingAs($this->admin)->get(route('activity-log.export', ['format' => $format]));
        $response->assertSuccessful();

        $base = $response->baseResponse;
        $this->assertInstanceOf(BinaryFileResponse::class, $base);
        $rows = IOFactory::load($base->getFile()->getPathname())->getActiveSheet()->toArray();

        return array_values(array_filter(
            array_map(fn (array $row) => (string) $row[3], array_slice($rows, 1)),
            fn (string $description) => str_starts_with($description, 'Entry '),
        ));
    }
}
