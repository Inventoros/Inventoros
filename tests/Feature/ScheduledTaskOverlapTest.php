<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;

/**
 * A scheduled task killed mid-run (a restarted container, a host that ends
 * long cron jobs) leaves its overlap lock behind. Laravel's default lock
 * lasts 24 hours, which silently stops the task for a day; each task gets a
 * window that fits how often it runs instead.
 */
final class ScheduledTaskOverlapTest extends TestCase
{
    /**
     * @return list<Event>
     */
    private function overlapGuarded(): array
    {
        return array_values(array_filter(
            app(Schedule::class)->events(),
            fn (Event $event): bool => $event->withoutOverlapping,
        ));
    }

    public function test_no_scheduled_task_keeps_its_overlap_lock_longer_than_two_hours(): void
    {
        $events = $this->overlapGuarded();
        $this->assertNotEmpty($events);

        foreach ($events as $event) {
            $this->assertLessThanOrEqual(120, $event->expiresAt, ($event->command ?? $event->description).' keeps its overlap lock for '.$event->expiresAt.' minutes');
        }
    }

    public function test_the_scheduler_driven_queue_drain_is_blocked_for_fifteen_minutes_at_most(): void
    {
        $drain = null;
        foreach (app(Schedule::class)->events() as $event) {
            if (str_contains((string) $event->command, 'queue:work --stop-when-empty')) {
                $drain = $event;
            }
        }

        $this->assertNotNull($drain);
        $this->assertTrue($drain->withoutOverlapping);
        $this->assertLessThanOrEqual(15, $drain->expiresAt);
    }

    public function test_the_scheduler_container_gets_time_to_finish_a_task_when_stopped(): void
    {
        foreach (['docker-compose.prod.yml', 'deploy/coolify/docker-compose.yml'] as $file) {
            $scheduler = Yaml::parseFile(base_path($file), Yaml::PARSE_CUSTOM_TAGS)['services']['scheduler'];

            $this->assertSame('120s', $scheduler['stop_grace_period'] ?? null, $file);
        }
    }
}
