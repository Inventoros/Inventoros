<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\SecurityEvent;
use App\Http\Controllers\Admin\FailedJobsController;
use App\Jobs\ProcessOrderImportJob;
use App\Jobs\ProcessProductImportJob;
use App\Models\ActivityLog;
use App\Models\Auth\Organization;
use App\Models\Role;
use App\Models\System\SystemSetting;
use App\Models\User;
use App\Support\FailedJobs;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Events\CallQueuedListener;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\SendQueuedMailable;
use Illuminate\Notifications\SendQueuedNotifications;
use Illuminate\Queue\Events\JobRetryRequested;
use Illuminate\Queue\Failed\DatabaseUuidFailedJobProvider;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

/** A job carrying data that must never reach the browser. */
class FailedJobsFixtureJob implements ShouldQueue
{
    use Queueable;

    public function __construct(public string $recipient = 'customer@secret.test', public string $body = 'PRIVATE-MAIL-BODY') {}

    public function handle(): void {}
}

/**
 * The failed jobs page. failed_jobs is shared by every organization, so only
 * installation administrators may see or act on it, and the payload (mail
 * addresses, bodies, serialized commands) never leaves the server.
 */
class FailedJobsPageTest extends TestCase
{
    use RefreshDatabase;

    private Organization $organization;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        SystemSetting::set('installed', true, 'boolean');

        $this->organization = Organization::create(['name' => 'Install Owner', 'email' => 'owner@example.com']);
        $this->admin = $this->makeUser($this->organization, 'admin@example.com', 'admin');
    }

    private function makeUser(Organization $organization, string $email, string $role): User
    {
        $user = User::create([
            'name' => $email,
            'email' => $email,
            'password' => bcrypt('password'),
            'organization_id' => $organization->id,
            'role' => $role,
        ]);

        if ($role === 'admin') {
            $systemRole = Role::firstOrCreate(
                ['slug' => 'system-administrator'],
                ['name' => 'Administrator', 'is_system' => true, 'permissions' => ['manage_organization']],
            );
            $user->roles()->syncWithoutDetaching([$systemRole->id]);
        }

        return $user;
    }

    /** A real queued payload, moved into failed_jobs. */
    private function failJob(?string $exception = null, ?callable $alter = null, ?object $job = null): string
    {
        Queue::connection('database')->push($job ?? new FailedJobsFixtureJob);
        $row = DB::table('jobs')->orderByDesc('id')->first();
        DB::table('jobs')->where('id', $row->id)->delete();

        $payload = json_decode($row->payload, true);
        if ($alter !== null) {
            $payload = $alter($payload);
        }

        $uuid = $payload['uuid'];
        $this->insertFailed($uuid, json_encode($payload), $exception);

        return $uuid;
    }

    private function insertFailed(string $uuid, string $payload, ?string $exception = null): void
    {
        DB::table('failed_jobs')->insert([
            'uuid' => $uuid,
            'connection' => 'database',
            'queue' => 'default',
            'payload' => $payload,
            'exception' => $exception ?? "RuntimeException: Mail server refused in /srv/app/x.php:3\nStack trace:\n#0 SECRET-TRACE",
            'failed_at' => now(),
        ]);
    }

    private function missingClass(): callable
    {
        return function (array $payload): array {
            $payload['displayName'] = 'Plugins\\Gone\\SendThing';
            $payload['data']['commandName'] = 'Plugins\\Gone\\SendThing';
            $payload['data']['command'] = 'O:23:"Plugins\\Gone\\SendThing":0:{}';

            return $payload;
        };
    }

    /** @return list<array{string, string}> */
    private function requests(string $uuid): array
    {
        return [
            ['get', route('settings.failed-jobs.index')],
            ['post', route('settings.failed-jobs.retry', $uuid)],
            ['post', route('settings.failed-jobs.retry-all')],
            ['delete', route('settings.failed-jobs.destroy', $uuid)],
        ];
    }

    private function assertUntouched(string $uuid): void
    {
        $this->assertDatabaseHas('failed_jobs', ['uuid' => $uuid]);
        $this->assertDatabaseCount('jobs', 0);
    }

    public function test_guests_are_sent_to_sign_in(): void
    {
        $uuid = $this->failJob();

        foreach ($this->requests($uuid) as [$method, $url]) {
            $this->{$method}($url)->assertRedirect(route('login'));
        }

        $this->assertUntouched($uuid);
    }

    /** @return array<string, array{string, bool}> */
    public static function outsiders(): array
    {
        return [
            'a member of the administrator organization' => ['member', false],
            'an administrator of another organization' => ['admin', true],
        ];
    }

    #[DataProvider('outsiders')]
    public function test_only_installation_administrators_get_in(string $role, bool $otherOrganization): void
    {
        $organization = $otherOrganization
            ? Organization::create(['name' => 'Other', 'email' => 'other@example.com'])
            : $this->organization;
        $user = $this->makeUser($organization, 'outsider@example.com', $role);
        $uuid = $this->failJob();

        foreach ($this->requests($uuid) as [$method, $url]) {
            $this->actingAs($user)->{$method}($url)->assertForbidden();
        }

        $this->assertUntouched($uuid);
    }

    public function test_the_page_lists_failed_jobs_without_their_payload(): void
    {
        $uuid = $this->failJob();

        $response = $this->actingAs($this->admin)->get(route('settings.failed-jobs.index'));

        $response->assertInertia(fn (Assert $page) => $page
            ->component('Settings/FailedJobs')
            ->where('supported', true)
            ->where('retentionDays', 30)
            ->has('jobs.data', 1, fn (Assert $job) => $job
                ->where('uuid', $uuid)
                ->where('name', FailedJobsFixtureJob::class)
                ->where('connection', 'database')
                ->where('queue', 'default')
                ->where('retryable', true)
                ->where('reason', null)
                ->where('error', 'RuntimeException: Mail server refused in /srv/app/x.php:3')
                ->has('failed_at')));

        $props = json_encode($response->viewData('page')['props']['jobs']);
        foreach (['payload', 'commandName', 'PRIVATE-MAIL-BODY', 'customer@secret.test', 'SECRET-TRACE', 'O:'.strlen(FailedJobsFixtureJob::class)] as $secret) {
            $this->assertStringNotContainsString($secret, $props);
        }
    }

    public function test_the_error_line_is_cleaned_and_cut(): void
    {
        $this->failJob('PDOException: Duplicate entry \'jane@customer.test\' at '.base_path('app/x.php')
            .' calling https://user:pw@hooks.test/in?token=abc123 (Connection: mysql, SQL: insert into jobs values (O:8:"Secret")) '
            .str_repeat('x', 600));
        $this->failJob(str_repeat('é', 600));

        $errors = collect($this->actingAs($this->admin)->get(route('settings.failed-jobs.index'))
            ->viewData('page')['props']['jobs']['data'])->pluck('error');

        $this->assertSame(str_repeat('é', 300), $errors[0]);
        $this->assertSame(
            'PDOException: Duplicate entry \'[email]\' at app'.DIRECTORY_SEPARATOR.'x.php calling https://hooks.test',
            str_replace('app/x.php', 'app'.DIRECTORY_SEPARATOR.'x.php', $errors[1]),
        );
    }

    public function test_the_list_is_paged_and_a_page_past_the_end_goes_to_the_last(): void
    {
        for ($i = 0; $i < 51; $i++) {
            $this->insertFailed((string) Str::uuid(), '{"displayName":"App\\\\Jobs\\\\X"}');
        }

        $this->actingAs($this->admin)->get(route('settings.failed-jobs.index'))
            ->assertInertia(fn (Assert $page) => $page->has('jobs.data', 50)->where('jobs.total', 51));

        $this->actingAs($this->admin)->get(route('settings.failed-jobs.index', ['page' => 9]))
            ->assertRedirect(route('settings.failed-jobs.index', ['page' => 2]));
    }

    public function test_retry_puts_the_job_back_on_the_queue_and_records_it(): void
    {
        $uuid = $this->failJob();

        $this->actingAs($this->admin)->post(route('settings.failed-jobs.retry', $uuid))
            ->assertRedirect()->assertSessionHas('success');

        $this->assertDatabaseMissing('failed_jobs', ['uuid' => $uuid]);
        $this->assertDatabaseCount('jobs', 1);
        $this->assertSame($uuid, json_decode(DB::table('jobs')->value('payload'), true)['uuid']);
        $this->assertLogged(SecurityEvent::FAILED_JOB_RETRIED, FailedJobsFixtureJob::class, $uuid);
    }

    public function test_a_job_whose_class_is_gone_cannot_be_retried(): void
    {
        $uuid = $this->failJob(alter: $this->missingClass());

        $this->actingAs($this->admin)->get(route('settings.failed-jobs.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('jobs.data.0.retryable', false)
                ->where('jobs.data.0.reason', 'missing_class'));

        $this->actingAs($this->admin)->post(route('settings.failed-jobs.retry', $uuid))
            ->assertRedirect()->assertSessionHas('error', 'This job cannot be retried: its class no longer exists.');

        $this->assertUntouched($uuid);
        $this->assertSame(0, ActivityLog::where('action', SecurityEvent::FAILED_JOB_RETRIED->value)->count());
    }

    public function test_an_unreadable_command_is_reported_and_kept(): void
    {
        $uuid = $this->failJob(alter: function (array $payload): array {
            $payload['data']['command'] = 'not-a-command';

            return $payload;
        });

        $this->actingAs($this->admin)->post(route('settings.failed-jobs.retry', $uuid))
            ->assertRedirect()->assertSessionHas('error', 'The job could not be retried. See the application log.');

        $this->assertUntouched($uuid);
    }

    public function test_an_unreadable_payload_still_lists(): void
    {
        $this->insertFailed('broken', 'not json');

        $this->actingAs($this->admin)->get(route('settings.failed-jobs.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('jobs.data.0.name', null)
                ->where('jobs.data.0.retryable', false));
    }

    public function test_retry_all_takes_retryable_jobs_only(): void
    {
        $first = $this->failJob();
        $gone = $this->failJob(alter: $this->missingClass());
        $second = $this->failJob();

        $this->actingAs($this->admin)->post(route('settings.failed-jobs.retry-all'))
            ->assertRedirect()->assertSessionHas('success', 'Jobs put back on the queue: 2.');

        $this->assertDatabaseCount('jobs', 2);
        $this->assertSame([$gone], DB::table('failed_jobs')->pluck('uuid')->all());
        $this->assertLogged(SecurityEvent::FAILED_JOB_RETRIED, FailedJobsFixtureJob::class, $first);
        $this->assertLogged(SecurityEvent::FAILED_JOB_RETRIED, FailedJobsFixtureJob::class, $second);
    }

    public function test_one_click_retries_one_batch_and_says_what_is_left(): void
    {
        $batch = FailedJobsController::RETRY_BATCH;
        for ($i = 0; $i < $batch + 3; $i++) {
            $this->failJob();
        }
        $gone = $this->failJob(alter: $this->missingClass());

        $this->actingAs($this->admin)->post(route('settings.failed-jobs.retry-all'))
            ->assertRedirect()
            ->assertSessionHas('success', "Jobs put back on the queue: {$batch}. Retryable jobs left: 3. Click Retry all again.");

        $this->assertDatabaseCount('jobs', $batch);
        $this->assertDatabaseCount('failed_jobs', 4);
        $this->assertTrue(Cache::lock('inventoros:failed-jobs', 1)->get(), 'The lock was not released.');
        Cache::lock('inventoros:failed-jobs')->forceRelease();

        $this->actingAs($this->admin)->post(route('settings.failed-jobs.retry-all'))
            ->assertSessionHas('success', 'Jobs put back on the queue: 3.');

        $this->assertSame([$gone], DB::table('failed_jobs')->pluck('uuid')->all());
    }

    public function test_the_count_of_jobs_left_stops_at_a_limit(): void
    {
        $uuid = $this->failJob();
        $payload = (string) DB::table('failed_jobs')->where('uuid', $uuid)->value('payload');
        $total = FailedJobsController::RETRY_BATCH + FailedJobs::COUNT_LIMIT + 5;
        // A backlog this size must not be read row by row after the batch.
        foreach (array_chunk(range(2, $total), 200) as $chunk) {
            DB::table('failed_jobs')->insert(array_map(fn (int $i): array => [
                'uuid' => (string) Str::uuid(),
                'connection' => 'database',
                'queue' => 'default',
                'payload' => $payload,
                'exception' => 'RuntimeException: x',
                'failed_at' => now(),
            ], $chunk));
        }

        $this->assertSame(['count' => 2, 'complete' => true], app(FailedJobs::class)->retryableCount(2));

        $limit = FailedJobs::COUNT_LIMIT;
        $this->actingAs($this->admin)->post(route('settings.failed-jobs.retry-all'))
            ->assertSessionHas('success', 'Jobs put back on the queue: '.FailedJobsController::RETRY_BATCH.". Retryable jobs left: {$limit}+. Click Retry all again.");
    }

    public function test_the_count_of_jobs_left_stops_reading_a_backlog_that_cannot_be_retried(): void
    {
        for ($i = 0; $i <= FailedJobsController::RETRY_BATCH; $i++) {
            $this->failJob();
        }
        $payload = json_decode((string) DB::table('failed_jobs')->value('payload'), true);
        $payload['data']['commandName'] = 'App\\Jobs\\RemovedLongAgoJob';
        // Thousands of jobs whose class is gone, then two that could be retried.
        foreach (array_chunk(range(1, FailedJobs::SCAN_LIMIT), 250) as $chunk) {
            DB::table('failed_jobs')->insert(array_map(fn (): array => [
                'uuid' => (string) Str::uuid(),
                'connection' => 'database',
                'queue' => 'default',
                'payload' => json_encode($payload),
                'exception' => 'RuntimeException: x',
                'failed_at' => now(),
            ], $chunk));
        }
        $this->failJob();
        $this->failJob();

        // The batch is full, one retryable job is read, then reading stops.
        $this->actingAs($this->admin)->post(route('settings.failed-jobs.retry-all'))
            ->assertSessionHas('success', 'Jobs put back on the queue: '.FailedJobsController::RETRY_BATCH.'. Retryable jobs left: 1+. Click Retry all again.');
        $this->assertSame(['count' => 1, 'complete' => false], app(FailedJobs::class)->retryableCount(10, 3));
    }

    public function test_a_large_backlog_that_cannot_be_retried_is_not_reported_as_work_left(): void
    {
        $this->insertUnretryable(FailedJobs::SCAN_LIMIT + 1);

        // Nothing can be retried, so a second click must not be asked for.
        foreach ([1, 2] as $click) {
            $this->actingAs($this->admin)->post(route('settings.failed-jobs.retry-all'))
                ->assertSessionHas('success', 'Jobs put back on the queue: 0.');
        }
    }

    public function test_a_full_batch_with_only_unretryable_jobs_after_it_reports_none_left(): void
    {
        for ($i = 0; $i < FailedJobsController::RETRY_BATCH; $i++) {
            $this->failJob();
        }
        $this->insertUnretryable(FailedJobs::SCAN_LIMIT + 1);

        $this->actingAs($this->admin)->post(route('settings.failed-jobs.retry-all'))
            ->assertSessionHas('success', 'Jobs put back on the queue: '.FailedJobsController::RETRY_BATCH.'.');
    }

    private function insertUnretryable(int $rows): void
    {
        $payload = json_decode((string) DB::table('failed_jobs')->value('payload') ?: '{}', true) ?: [];
        $payload['displayName'] = 'App\\Jobs\\RemovedLongAgoJob';
        $payload['data']['commandName'] = 'App\\Jobs\\RemovedLongAgoJob';
        foreach (array_chunk(range(1, $rows), 250) as $chunk) {
            DB::table('failed_jobs')->insert(array_map(fn (): array => [
                'uuid' => (string) Str::uuid(),
                'connection' => 'database',
                'queue' => 'default',
                'payload' => json_encode($payload),
                'exception' => 'RuntimeException: x',
                'failed_at' => now(),
            ], $chunk));
        }
    }

    public function test_retry_all_stops_when_its_time_is_up(): void
    {
        $this->failJob();
        $this->failJob();
        Event::listen(JobRetryRequested::class, fn () => $this->travel(1)->minutes());

        $this->actingAs($this->admin)->post(route('settings.failed-jobs.retry-all'))
            ->assertSessionHas('success', 'Jobs put back on the queue: 1. Retryable jobs left: 1. Click Retry all again.');

        $this->assertDatabaseCount('jobs', 1);
    }

    public function test_jobs_that_cannot_be_read_do_not_hold_up_the_batch(): void
    {
        for ($i = 0; $i < FailedJobsController::RETRY_BATCH; $i++) {
            $this->failJob(alter: function (array $payload): array {
                $payload['data']['command'] = 'not-a-command';

                return $payload;
            });
        }
        $this->failJob();

        $this->actingAs($this->admin)->post(route('settings.failed-jobs.retry-all'))
            ->assertSessionHas('error', 'Jobs put back on the queue: 1. Jobs that could not be retried: 50. Retryable jobs left: 50. See the application log.');

        $this->assertDatabaseCount('jobs', 1);
    }

    public function test_a_job_removed_during_retry_all_is_not_reported_as_retried(): void
    {
        $first = $this->failJob();
        $second = $this->failJob();
        Event::listen(JobRetryRequested::class, fn () => DB::table('failed_jobs')->where('uuid', $second)->delete());

        // Not a failure either: nothing was logged that the admin could look up.
        $this->actingAs($this->admin)->post(route('settings.failed-jobs.retry-all'))
            ->assertSessionHas('success', 'Jobs put back on the queue: 1.');

        $this->assertLogged(SecurityEvent::FAILED_JOB_RETRIED, FailedJobsFixtureJob::class, $first);
        $this->assertSame(1, ActivityLog::where('action', SecurityEvent::FAILED_JOB_RETRIED->value)->count());
    }

    public function test_a_job_removed_while_it_is_retried_is_reported_gone(): void
    {
        $uuid = $this->failJob();
        // The nightly prune, say, between the page's lookup and the retry:
        // queue:retry no longer finds it.
        $this->app->instance('queue.failer', new class(app('db'), config('database.default'), 'failed_jobs') extends DatabaseUuidFailedJobProvider
        {
            public function find($id)
            {
                return null;
            }
        });

        $this->actingAs($this->admin)->post(route('settings.failed-jobs.retry', $uuid))
            ->assertRedirect()->assertSessionHas('error', 'That failed job is no longer in the list.');

        $this->assertDatabaseCount('jobs', 0);
        $this->assertSame(0, ActivityLog::where('action', SecurityEvent::FAILED_JOB_RETRIED->value)->count());
    }

    public function test_names_and_links_are_cleaned(): void
    {
        $this->failJob('RuntimeException: redis://:hunter2@cache.test:6379/0 and https://hooks.test/services/T000/SECRET', function (array $payload): array {
            $payload['displayName'] = 'Mail to jane@customer.test';

            return $payload;
        });

        $job = $this->actingAs($this->admin)->get(route('settings.failed-jobs.index'))
            ->viewData('page')['props']['jobs']['data'][0];

        $this->assertSame('Mail to [email]', $job['name']);
        $this->assertSame('RuntimeException: redis://cache.test:6379 and https://hooks.test', $job['error']);
    }

    /** @return array<string, array{class-string}> */
    public static function wrappers(): array
    {
        return [
            'mail' => [SendQueuedMailable::class],
            'notification' => [SendQueuedNotifications::class],
            'listener' => [CallQueuedListener::class],
        ];
    }

    #[DataProvider('wrappers')]
    public function test_a_queued_wrapper_needs_the_class_it_wraps(string $wrapper): void
    {
        $this->failJob(alter: function (array $payload) use ($wrapper): array {
            $payload['displayName'] = 'Plugins\\Gone\\Thing';
            $payload['data']['commandName'] = $wrapper;

            return $payload;
        });

        $this->actingAs($this->admin)->get(route('settings.failed-jobs.index'))
            ->assertInertia(fn (Assert $page) => $page->where('jobs.data.0.retryable', false));
    }

    /** @return array<string, array{object}> */
    public static function imports(): array
    {
        return [
            'orders' => [new ProcessOrderImportJob(1, 1, 'local', 'imports/gone.csv', false)],
            'products' => [new ProcessProductImportJob(1, 1, 'local', 'imports/gone.csv')],
        ];
    }

    #[DataProvider('imports')]
    public function test_a_failed_import_cannot_be_retried_but_can_be_deleted(object $import): void
    {
        $uuid = $this->failJob(job: $import);

        $this->actingAs($this->admin)->get(route('settings.failed-jobs.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('jobs.data.0.retryable', false)
                ->where('jobs.data.0.reason', 'import_upload_gone'));

        $this->actingAs($this->admin)->post(route('settings.failed-jobs.retry', $uuid))
            ->assertRedirect()
            ->assertSessionHas('error', 'Cannot be retried: a failed import deletes its uploaded file. Import the file again.');
        $this->actingAs($this->admin)->post(route('settings.failed-jobs.retry-all'))
            ->assertSessionHas('success', 'Jobs put back on the queue: 0.');

        $this->assertUntouched($uuid);

        $this->actingAs($this->admin)->delete(route('settings.failed-jobs.destroy', $uuid))->assertSessionHas('success');
        $this->assertDatabaseCount('failed_jobs', 0);
    }

    public function test_delete_removes_the_job_and_records_it(): void
    {
        $uuid = $this->failJob(alter: $this->missingClass());

        $this->actingAs($this->admin)->delete(route('settings.failed-jobs.destroy', $uuid))
            ->assertRedirect()->assertSessionHas('success');

        $this->assertDatabaseCount('failed_jobs', 0);
        $this->assertDatabaseCount('jobs', 0);
        $this->assertLogged(SecurityEvent::FAILED_JOB_DELETED, 'Plugins\\Gone\\SendThing', $uuid);
    }

    public function test_a_job_that_is_already_gone_is_reported(): void
    {
        foreach (['post' => 'settings.failed-jobs.retry', 'delete' => 'settings.failed-jobs.destroy'] as $method => $name) {
            $this->actingAs($this->admin)->{$method}(route($name, (string) Str::uuid()))
                ->assertRedirect()->assertSessionHas('error', 'That failed job is no longer in the list.');
        }
    }

    public function test_two_actions_cannot_run_at_once(): void
    {
        $uuid = $this->failJob();
        $this->assertTrue(Cache::lock('inventoros:failed-jobs', 60)->get());

        foreach (array_slice($this->requests($uuid), 1) as [$method, $url]) {
            $this->actingAs($this->admin)->{$method}($url)->assertRedirect()->assertSessionHas('error');
        }

        $this->assertUntouched($uuid);
    }

    public function test_the_database_failed_driver_identifies_jobs_by_id(): void
    {
        $uuid = $this->failJob();
        config(['queue.failed.driver' => 'database']);
        app()->forgetInstance('queue.failer');
        $id = (string) DB::table('failed_jobs')->value('id');

        $this->actingAs($this->admin)->get(route('settings.failed-jobs.index'))
            ->assertInertia(fn (Assert $page) => $page->where('jobs.data.0.uuid', $id));

        $this->actingAs($this->admin)->post(route('settings.failed-jobs.retry', $id))->assertSessionHas('success');

        $this->assertDatabaseMissing('failed_jobs', ['uuid' => $uuid]);
        $this->assertDatabaseCount('jobs', 1);
    }

    public function test_an_id_too_large_for_the_id_column_is_reported_gone_without_a_query(): void
    {
        $uuid = $this->failJob();
        config(['queue.failed.driver' => 'database']);
        app()->forgetInstance('queue.failer');
        // PostgreSQL rejects a value past bigint (SQLSTATE 22003) instead of
        // matching nothing, so it must never reach the query.
        $tooLarge = str_repeat('9', 20);
        $queries = [];
        DB::listen(function ($query) use (&$queries): void {
            if (str_contains($query->sql, 'failed_jobs')) {
                $queries[] = $query->bindings;
            }
        });

        foreach (['post' => 'settings.failed-jobs.retry', 'delete' => 'settings.failed-jobs.destroy'] as $method => $name) {
            $this->actingAs($this->admin)->{$method}(route($name, $tooLarge))
                ->assertRedirect()->assertSessionHas('error', 'That failed job is no longer in the list.');
        }

        $this->assertNotContains([$tooLarge], $queries);
        $this->assertUntouched($uuid);
    }

    public function test_other_failed_drivers_only_get_a_note(): void
    {
        $uuid = $this->failJob();
        config(['queue.failed.driver' => 'null']);
        app()->forgetInstance('queue.failer');

        $this->actingAs($this->admin)->get(route('settings.failed-jobs.index'))
            ->assertInertia(fn (Assert $page) => $page->where('supported', false)->where('jobs', null));

        foreach (array_slice($this->requests($uuid), 1) as [$method, $url]) {
            $this->actingAs($this->admin)->{$method}($url)->assertNotFound();
        }

        $this->assertUntouched($uuid);
    }

    private function assertLogged(SecurityEvent $event, string $name, string $uuid): void
    {
        $logged = ActivityLog::where('action', $event->value)->get()
            ->first(fn (ActivityLog $log) => ($log->properties['uuid'] ?? null) === $uuid);

        if ($logged === null) {
            throw new RuntimeException("No {$event->value} entry for {$uuid}.");
        }

        $this->assertSame($name, $logged->properties['job']);
        $this->assertSame($this->admin->id, $logged->user_id);
        $this->assertSame($this->organization->id, $logged->organization_id);
    }
}
