<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Mail\TestEmail;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\SendQueuedMailable;
use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionClass;
use Tests\TestCase;

final class QueuedMailRetriesTest extends TestCase
{
    private const FLAGS = '--tries=3 --backoff=60,300,900';

    /**
     * @return list<class-string<Mailable>>
     */
    private function mailables(): array
    {
        $classes = [];
        foreach (File::allFiles(app_path()) as $file) {
            if (! str_contains($file->getPath(), DIRECTORY_SEPARATOR.'Mail')) {
                continue;
            }
            $class = 'App\\'.str_replace(['/', '\\', '.php'], ['\\', '\\', ''], substr($file->getPathname(), strlen(app_path()) + 1));
            if (class_exists($class) && is_subclass_of($class, Mailable::class) && ! (new ReflectionClass($class))->isAbstract()) {
                $classes[] = $class;
            }
        }

        return $classes;
    }

    public function test_the_scheduled_worker_retries_with_backoff(): void
    {
        config(['queue.run_via_scheduler' => true]);
        $event = collect(app(Schedule::class)->events())
            ->first(fn (Event $e) => str_contains((string) $e->command, 'queue:work --'));

        $this->assertNotNull($event);
        $this->assertStringContainsString(self::FLAGS, $event->command);
        $this->assertStringContainsString('--stop-when-empty', $event->command);
        $this->assertStringContainsString('--max-time=50', $event->command);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function workerFiles(): iterable
    {
        yield 'docker-compose.prod.yml' => ['docker-compose.prod.yml'];
        yield 'deploy/coolify/docker-compose.yml' => ['deploy/coolify/docker-compose.yml'];
        yield 'deploy/systemd/inventoros-worker.service' => ['deploy/systemd/inventoros-worker.service'];
    }

    #[DataProvider('workerFiles')]
    public function test_deployed_workers_use_the_same_retry_flags(string $file): void
    {
        $contents = (string) file_get_contents(base_path($file));
        $this->assertStringContainsString('--tries=3', $contents);
        $this->assertTrue(
            str_contains($contents, '--backoff=60,300,900') || str_contains($contents, '"--backoff=60,300,900"'),
            "{$file} has no backoff"
        );
    }

    public function test_every_mailable_reports_three_tries_and_the_backoff(): void
    {
        $mailables = $this->mailables();
        $this->assertNotEmpty($mailables);

        foreach ($mailables as $class) {
            $reflection = new ReflectionClass($class);
            $mailable = $reflection->newInstanceWithoutConstructor();

            $this->assertSame(3, $mailable->tries ?? null, "{$class} tries");
            $this->assertSame([60, 300, 900], $mailable->backoff(), "{$class} backoff");
        }
    }

    public function test_a_queued_mailable_job_carries_the_retry_settings(): void
    {
        $mailable = (new ReflectionClass(TestEmail::class))->newInstanceWithoutConstructor();
        $job = new SendQueuedMailable($mailable);

        $this->assertSame(3, $job->tries);
        $this->assertSame([60, 300, 900], $job->backoff());
    }
}
