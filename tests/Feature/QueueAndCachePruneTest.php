<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Failed jobs and expired rows of the database cache are pruned nightly, so
 * neither table grows for ever.
 */
final class QueueAndCachePruneTest extends TestCase
{
    use RefreshDatabase;

    private function scheduled(string $command): ?Event
    {
        foreach (app(Schedule::class)->events() as $event) {
            if (str_contains((string) $event->command, $command)) {
                return $event;
            }
        }

        return null;
    }

    private function failedJob(\DateTimeInterface $failedAt): string
    {
        $uuid = (string) Str::uuid();
        DB::table('failed_jobs')->insert([
            'uuid' => $uuid,
            'connection' => 'database',
            'queue' => 'default',
            'payload' => '{}',
            'exception' => 'RuntimeException: boom',
            'failed_at' => $failedAt,
        ]);

        return $uuid;
    }

    public function test_failed_jobs_are_kept_thirty_days_by_default(): void
    {
        $event = $this->scheduled('queue:prune-failed');

        $this->assertNotNull($event, 'queue:prune-failed is not scheduled.');
        $this->assertStringContainsString('--hours=720', (string) $event->command);
        $this->assertTrue($event->filtersPass($this->app));
    }

    public function test_the_nightly_prune_removes_only_failed_jobs_older_than_the_window(): void
    {
        $old = $this->failedJob(now()->subDays(31));
        $recent = $this->failedJob(now()->subDay());

        $this->artisan('queue:prune-failed', ['--hours' => config('queue.failed.prune_hours')])->assertSuccessful();

        $this->assertDatabaseMissing('failed_jobs', ['uuid' => $old]);
        $this->assertDatabaseHas('failed_jobs', ['uuid' => $recent]);
    }

    public function test_failed_jobs_are_not_pruned_where_the_store_cannot_prune(): void
    {
        config(['queue.failed.driver' => 'null']);
        $this->app->forgetInstance('queue.failer');

        $this->assertFalse($this->scheduled('queue:prune-failed')->filtersPass($this->app));
    }

    public function test_expired_database_cache_rows_are_deleted_and_live_ones_kept(): void
    {
        DB::table('cache')->insert([
            ['key' => 'expired', 'value' => 's:1:"x";', 'expiration' => now()->subMinute()->getTimestamp()],
            ['key' => 'live', 'value' => 's:1:"y";', 'expiration' => now()->addHour()->getTimestamp()],
        ]);
        DB::table('cache_locks')->insert([
            ['key' => 'stale-lock', 'owner' => 'a', 'expiration' => now()->subMinute()->getTimestamp()],
            ['key' => 'held-lock', 'owner' => 'b', 'expiration' => now()->addHour()->getTimestamp()],
        ]);

        $this->artisan('cache:prune-expired-rows')
            ->expectsOutputToContain('Deleted 2 expired')
            ->assertSuccessful();

        $this->assertSame(['live'], DB::table('cache')->pluck('key')->all());
        $this->assertSame(['held-lock'], DB::table('cache_locks')->pluck('key')->all());
        $this->assertNotNull($this->scheduled('cache:prune-expired-rows'));
    }

    public function test_many_expired_rows_are_deleted_in_batches(): void
    {
        $expired = now()->subMinute()->getTimestamp();
        foreach (array_chunk(range(1, 2500), 500) as $chunk) {
            DB::table('cache')->insert(array_map(fn (int $i) => ['key' => "k{$i}", 'value' => 'x', 'expiration' => $expired], $chunk));
        }

        $this->artisan('cache:prune-expired-rows')->assertSuccessful();

        $this->assertSame(0, DB::table('cache')->count());
    }

    public function test_the_prune_finds_expired_rows_through_an_index(): void
    {
        // Rate limiter keys alone add a row per user and route; without an
        // index each nightly batch reads the whole table.
        foreach (['cache', 'cache_locks'] as $table) {
            $indexed = collect(Schema::getIndexes($table))
                ->contains(fn (array $index): bool => array_values($index['columns']) === ['expiration']);

            $this->assertTrue($indexed, "{$table}.expiration has no index.");
        }
    }
}
