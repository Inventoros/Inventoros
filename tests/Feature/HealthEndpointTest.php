<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * /up is the container health check. It answers only when the database does,
 * so the worker and scheduler start once the app can reach it, and it stays
 * up in maintenance mode so an update does not mark the container unhealthy.
 */
final class HealthEndpointTest extends TestCase
{
    protected function tearDown(): void
    {
        if (app()->isDownForMaintenance()) {
            Artisan::call('up');
        }

        parent::tearDown();
    }

    public function test_up_answers_when_the_database_does(): void
    {
        $this->get('/up')->assertOk();
    }

    public function test_up_fails_when_the_database_cannot_be_reached(): void
    {
        // Whatever the suite runs on (SQLite, MySQL or PostgreSQL), the
        // default connection becomes one that cannot open.
        config([
            'app.debug' => false,
            'database.connections.unreachable' => [
                'driver' => 'sqlite',
                'database' => storage_path('app/no-such-directory/missing.sqlite'),
                'prefix' => '',
            ],
            'database.default' => 'unreachable',
        ]);
        DB::purge('unreachable');

        $this->get('/up')->assertStatus(500);
    }

    public function test_up_answers_in_maintenance_mode(): void
    {
        Artisan::call('down');

        $this->get('/up')->assertOk();
        $this->get('/login')->assertStatus(503);
    }
}
