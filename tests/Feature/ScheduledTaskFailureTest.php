<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Support\SchedulerHealth;
use Illuminate\Console\Events\ScheduledTaskStarting;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

/**
 * A scheduled task that keeps failing (a non-zero exit code or an
 * exception) is reported on the dashboard, and a passing run clears it.
 */
final class ScheduledTaskFailureTest extends TestCase
{
    use RefreshDatabase;

    private bool $passes = false;

    private int $runs = 0;

    protected function setUp(): void
    {
        parent::setUp();

        // Freeze the clock from the first run: otherwise the first
        // schedule:run sees real time and travel() freezes a later second,
        // so a first failure can look a second older than three intervals.
        $this->travelTo(now()->startOfMinute());
    }

    /**
     * Only the tasks of the test are scheduled, so schedule:run does not
     * start the application's own (queue workers and the like).
     */
    private function schedule(): Schedule
    {
        $schedule = new Schedule;
        $this->app->instance(Schedule::class, $schedule);

        return $schedule;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function failing(): array
    {
        return array_values(array_filter(
            app(SchedulerHealth::class)->warnings(),
            fn (array $warning): bool => $warning['type'] === 'scheduled_task_failing',
        ));
    }

    private function runScheduler(): void
    {
        $this->artisan('schedule:run');
        $this->travel(1)->minutes();
    }

    public function test_a_task_failing_three_times_in_a_row_is_reported_and_a_passing_run_clears_it(): void
    {
        $this->schedule()->call(function () {
            $this->runs++;

            return $this->passes;
        })->everyMinute()->name('reorder-check');

        $this->runScheduler();
        $this->runScheduler();
        $this->assertSame([], $this->failing(), 'Two failures are not reported yet.');

        $this->runScheduler();
        $this->assertSame(3, $this->runs);
        $failing = $this->failing();
        $this->assertCount(1, $failing);
        $this->assertSame('reorder-check', $failing[0]['task']);
        $this->assertSame(3, $failing[0]['count']);
        $this->assertNotNull($failing[0]['last_run']);

        $this->passes = true;
        $this->runScheduler();
        $this->assertSame([], $this->failing());
    }

    public function test_a_run_skipped_because_the_last_one_is_still_going_counts_as_neither(): void
    {
        $event = $this->schedule()->call(fn () => false)->everyMinute()->name('slow-task')->withoutOverlapping(10);

        // Another scheduler takes the overlap lock between this one's
        // filter check and the run: the run is skipped, but Laravel still
        // reports it finished (with the exit code of the run before).
        $race = false;
        Event::listen(ScheduledTaskStarting::class, function () use (&$race, $event) {
            if ($race) {
                $event->mutex->create($event);
            }
        });

        $this->runScheduler();

        $race = true;
        $this->runScheduler();
        $race = false;
        $this->assertTrue($event->skippedBecauseOverlapping);
        $event->mutex->forget($event);

        $this->runScheduler();
        $this->assertSame([], $this->failing(), 'A skip is neither a success nor a failure.');

        $this->runScheduler();
        $this->assertSame(3, $this->failing()[0]['count'] ?? null);
    }

    public function test_a_skipped_first_run_is_not_a_success(): void
    {
        $event = $this->schedule()->call(fn () => false)->everyMinute()->name('slow-task')->withoutOverlapping(10);
        Event::listen(ScheduledTaskStarting::class, fn () => $event->mutex->create($event));

        $this->runScheduler();

        $this->assertTrue($event->skippedBecauseOverlapping);
        $this->assertSame([], Cache::get(SchedulerHealth::TASKS_KEY, []));
    }

    public function test_an_exception_counts_as_a_failure(): void
    {
        $this->schedule()->call(function () {
            throw new \RuntimeException('carrier API down');
        })->everyMinute()->name('tracking');

        $this->runScheduler();
        $this->runScheduler();
        $this->runScheduler();

        $this->assertSame(3, $this->failing()[0]['count'] ?? null);
    }

    public function test_a_command_exiting_non_zero_is_counted_once_per_run(): void
    {
        $this->schedule()->exec(escapeshellarg(PHP_BINARY).' -r "exit(3);"')->everyMinute();

        $this->runScheduler();
        $this->runScheduler();
        $this->runScheduler();

        $failing = $this->failing();
        $this->assertCount(1, $failing);
        $this->assertSame(3, $failing[0]['count']);
        $this->assertStringContainsString('exit(3)', $failing[0]['task']);
    }

    public function test_a_rare_task_is_reported_when_it_has_not_succeeded_for_three_of_its_intervals(): void
    {
        $this->schedule()->call(fn () => $this->passes)->hourly()->name('rates');

        $this->passes = true;
        $this->travelTo(now()->startOfHour());
        $this->artisan('schedule:run');

        // Skipped for a while (a filter, a host outage), then one failure.
        $this->passes = false;
        $this->travel(4)->hours();
        $this->artisan('schedule:run');

        $this->assertSame(1, $this->failing()[0]['count'] ?? null);
    }

    public function test_a_task_that_has_not_failed_recently_is_no_longer_reported(): void
    {
        $this->schedule()->call(fn () => false)->everyMinute()->name('retired');

        $this->runScheduler();
        $this->runScheduler();
        $this->runScheduler();
        $this->assertCount(1, $this->failing());

        // Removed from the schedule or skipped by its filter since.
        $this->travel(2)->days();
        $this->assertSame([], $this->failing());
    }
}
