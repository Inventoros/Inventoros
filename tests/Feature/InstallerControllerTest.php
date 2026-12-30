<?php

namespace Tests\Feature;

use App\Http\Controllers\Install\InstallerController;
use App\Models\System\SystemSetting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Symfony\Component\Process\PhpExecutableFinder;
use Symfony\Component\Process\Process;
use Symfony\Component\Yaml\Yaml;
use Tests\Feature\Concerns\UnlocksInstaller;
use Tests\TestCase;

class InstallerControllerTest extends TestCase
{
    use RefreshDatabase;
    use UnlocksInstaller;

    public function test_create_admin_is_blocked_after_installation_completes(): void
    {
        SystemSetting::set('installed', true, 'boolean');

        $response = $this->postJson('/install/admin', [
            'organization_name' => 'Hijack Org',
            'admin_name' => 'Mallory',
            'admin_email' => 'mallory@example.com',
            'admin_password' => 'StrongPass123',
            'admin_password_confirmation' => 'StrongPass123',
        ]);

        $response->assertStatus(403);
        $response->assertJson([
            'success' => false,
            'message' => 'Application is already installed.',
        ]);

        $this->assertDatabaseMissing('users', ['email' => 'mallory@example.com']);
        $this->assertDatabaseMissing('organizations', ['name' => 'Hijack Org']);
    }

    public function test_installer_php_requirement_matches_composer_json(): void
    {
        // The wizard used to advertise PHP 8.2 while the locked dependencies
        // need far newer; the stated minimum must be composer.json's.
        $composer = json_decode((string) file_get_contents(base_path('composer.json')), true);
        $minimum = ltrim((string) $composer['require']['php'], '^~>=');

        $this->unlockInstaller();

        $response = $this->get('/install/requirements');

        $response->assertOk();
        $php = collect($response->viewData('page')['props']['requirements'])->firstWhere('name', 'PHP Version');
        $this->assertStringStartsWith($minimum, $php['required']);
    }

    public function test_installer_accepts_php_8_4_1_and_newer_including_8_5(): void
    {
        $supported = fn (string $version) => InstallerController::phpVersionSupported($version);

        $this->assertFalse($supported('8.3.20'));
        $this->assertFalse($supported('8.4.0'));
        $this->assertTrue($supported('8.4.1'));
        $this->assertTrue($supported('8.4.13'));
        // phpoffice/phpspreadsheet 5.x (Laravel Excel 4) installs on PHP 8.5.
        $this->assertTrue($supported('8.5.0'));
        $this->assertTrue($supported('8.5.4'));
    }

    public function test_installer_refuses_php_8_6_which_ci_does_not_test(): void
    {
        $supported = fn (string $version) => InstallerController::phpVersionSupported($version);

        $this->assertFalse($supported('8.6.0'));
        $this->assertFalse($supported('8.6.0-dev'));
        $this->assertFalse($supported('9.0.0'));
    }

    public function test_installer_php_ceiling_is_the_newest_php_ci_tests(): void
    {
        // The supported range ends where the test workflow stops testing:
        // a PHP minor no job runs on is not offered to installs.
        $versions = [];
        foreach (Yaml::parseFile(base_path('.github/workflows/tests.yml'))['jobs'] as $job) {
            foreach ($job['steps'] ?? [] as $step) {
                if (isset($step['with']['php-version'])) {
                    $versions[] = (string) $step['with']['php-version'];
                }
            }
        }
        $this->assertNotSame([], $versions);
        usort($versions, 'version_compare');
        [$major, $minor] = array_map('intval', explode('.', end($versions)));

        $this->assertSame($major.'.'.($minor + 1), InstallerController::PHP_MAX_EXCLUSIVE);
    }

    public function test_installer_php_ceiling_is_no_higher_than_the_locked_phpspreadsheet(): void
    {
        // If phpspreadsheet is ever locked to a release with a PHP upper bound
        // again, this fails until the installer's ceiling is at or below it.
        $lock = json_decode((string) file_get_contents(base_path('composer.lock')), true);
        $package = collect($lock['packages'])->firstWhere('name', 'phpoffice/phpspreadsheet');
        $this->assertNotNull($package);

        preg_match('/<\s*([0-9.]+)/', (string) ($package['require']['php'] ?? ''), $m);
        $lockCeiling = $m[1] ?? null;

        $ceiling = InstallerController::PHP_MAX_EXCLUSIVE;
        $this->assertNotNull($ceiling);
        if ($lockCeiling !== null) {
            $this->assertTrue(version_compare($ceiling, $lockCeiling, '<='), "Installer ceiling {$ceiling} is above the locked phpspreadsheet's {$lockCeiling}.");
        }
    }

    public function test_requirements_page_states_the_upper_bound(): void
    {
        $this->unlockInstaller();

        $response = $this->get('/install/requirements');

        $php = collect($response->viewData('page')['props']['requirements'])->firstWhere('name', 'PHP Version');
        $this->assertSame('8.4.1 or newer, below 8.6', $php['required']);
        $this->assertSame(InstallerController::phpVersionSupported(PHP_VERSION), $php['met']);
    }

    public function test_release_package_max_php_matches_the_installer_ceiling(): void
    {
        // release.json's max_php is what the in-app updater checks on an
        // existing install; it must allow exactly what the installer allows.
        $process = new Process(
            [(new PhpExecutableFinder)->find(), base_path('deploy/cpanel/build-release.php'), '--php-range'],
            base_path(),
            ['INVENTOROS_MAX_PHP' => false],
        );
        $process->mustRun();
        $range = json_decode($process->getOutput(), true);

        [$major, $minor] = array_map('intval', explode('.', (string) InstallerController::PHP_MAX_EXCLUSIVE));
        $this->assertSame(InstallerController::PHP_MIN, $range['min_php']);
        $this->assertSame($major.'.'.($minor - 1), $range['max_php']);
    }

    public function test_database_step_accepts_the_numeric_port_the_wizard_sends(): void
    {
        // The wizard posts `port` as a JSON number. Writing it to .env used to
        // hit quoteEnvValue(string) with an int: a TypeError, so every install
        // through the browser died with a bare 500 on the database step.
        $envFile = storage_path('app/testing/installer.env');
        File::ensureDirectoryExists(dirname($envFile));
        file_put_contents($envFile, "APP_NAME=Inventoros\nDB_CONNECTION=sqlite\n");

        $this->app->bind(InstallerController::class, fn () => new class($envFile) extends InstallerController
        {
            public function __construct(private string $testEnvFile) {}

            protected function envFilePath(): string
            {
                return $this->testEnvFile;
            }

            // Only the .env this step writes is under test here.
            protected function prepareDatabase(string $driver, array $input, bool $reset): void {}
        });
        Artisan::shouldReceive('call')->andReturn(0);
        $this->unlockInstaller();

        $response = $this->postJson('/install/database/install', [
            'driver' => 'mysql',
            'host' => '127.0.0.1',
            'port' => 3306,
            'database' => 'inventoros',
            'username' => 'inventoros',
            'password' => 'secret',
        ]);

        $this->assertNotSame('Server Error', $response->json('message'));
        $env = (string) file_get_contents($envFile);
        $this->assertStringContainsString('DB_CONNECTION="mysql"', $env);
        $this->assertStringContainsString('DB_PORT="3306"', $env);

        File::deleteDirectory(storage_path('app/testing'));
    }
}
