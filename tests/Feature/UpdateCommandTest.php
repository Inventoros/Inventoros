<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\UpdateService;
use Tests\TestCase;

final class UpdateCommandTest extends TestCase
{
    public function test_an_update_from_the_console_prints_the_maintenance_bypass_link(): void
    {
        $secret = null;
        $this->mock(UpdateService::class, function ($mock) use (&$secret) {
            $mock->shouldReceive('isUpdateAvailable')->andReturn(true);
            $mock->shouldReceive('getLatestRelease')->andReturn(['version' => '9.9.9']);
            $mock->shouldReceive('getCurrentVersion')->andReturn('3.1.0');
            $mock->shouldReceive('update')->once()->andReturnUsing(function ($url, $progress, $bypassSecret) use (&$secret) {
                $secret = $bypassSecret;

                return ['success' => true, 'message' => 'Update completed successfully'];
            });
        });

        $this->artisan('app:update')
            ->expectsConfirmation('Do you want to proceed with the update?', 'yes')
            ->expectsOutputToContain(url('/').'/')
            ->assertSuccessful();

        $this->assertMatchesRegularExpression('/^[a-f0-9]{32}$/', (string) $secret);
    }

    public function test_a_restore_from_the_console_prints_the_maintenance_bypass_link(): void
    {
        $backup = tempnam(sys_get_temp_dir(), 'backup');
        $secret = null;
        $this->mock(UpdateService::class, function ($mock) use (&$secret) {
            $mock->shouldReceive('restoreFromBackup')->once()->andReturnUsing(function ($path, $bypassSecret) use (&$secret) {
                $secret = $bypassSecret;

                return ['success' => true, 'message' => 'Backup restored successfully'];
            });
        });

        try {
            $this->artisan('app:update', ['--restore' => $backup])
                ->expectsConfirmation('Are you sure you want to restore from this backup? This will overwrite the current installation.', 'yes')
                ->expectsOutputToContain(url('/').'/')
                ->assertSuccessful();
        } finally {
            @unlink($backup);
        }

        $this->assertMatchesRegularExpression('/^[a-f0-9]{32}$/', (string) $secret);
    }
}
