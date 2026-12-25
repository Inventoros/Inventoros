<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\Update\FileUpdateService;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

final class FileUpdateServiceTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        parent::setUp();

        $this->root = storage_path('framework/testing/replace_files_'.uniqid());
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->root);

        parent::tearDown();
    }

    public function test_replace_files_throws_when_copy_fails(): void
    {
        // First directory ('app'): source exists, dest exists, delete ok,
        // but copyDirectory fails -> must throw.
        File::shouldReceive('exists')->andReturn(true);
        File::shouldReceive('deleteDirectory')->andReturn(true);
        File::shouldReceive('copyDirectory')->andReturn(false);
        File::shouldReceive('copy')->andReturn(true);

        $this->expectException(\RuntimeException::class);

        app(FileUpdateService::class)->replaceFiles('/tmp/source');
    }

    public function test_a_failed_restore_copy_leaves_the_installed_directory_in_place(): void
    {
        $base = $this->root.'/app';
        $backup = $this->root.'/backup';
        File::ensureDirectoryExists($base.'/vendor');
        File::put($base.'/vendor/autoload.php', 'installed');
        File::ensureDirectoryExists($backup.'/vendor');
        File::put($backup.'/vendor/autoload.php', 'from the backup');

        // The disk fills up halfway through copying the backup's vendor/.
        File::partialMock()->shouldReceive('copyDirectory')->andReturnUsing(function (string $from, string $to): bool {
            File::ensureDirectoryExists($to);

            return false;
        });

        try {
            (new FileUpdateService($base, $this->root.'/web', $this->root.'/temp'))->replaceFiles($backup);
            $this->fail('A failed copy must throw.');
        } catch (\RuntimeException) {
            // expected
        }

        $this->assertSame('installed', File::get($base.'/vendor/autoload.php'));
        $this->assertSame(['vendor'], array_values(array_diff(scandir($base), ['.', '..'])), 'No staged copy may be left behind.');
    }

    public function test_a_restore_swaps_each_directory_whole(): void
    {
        $base = $this->root.'/app';
        $backup = $this->root.'/backup';
        File::ensureDirectoryExists($base.'/app');
        File::put($base.'/app/Added.php', 'added by the update');
        File::put($base.'/app/Kept.php', 'new');
        File::ensureDirectoryExists($backup.'/app');
        File::put($backup.'/app/Kept.php', 'old');

        (new FileUpdateService($base, $this->root.'/web', $this->root.'/temp'))->replaceFiles($backup);

        $this->assertSame('old', File::get($base.'/app/Kept.php'));
        $this->assertFileDoesNotExist($base.'/app/Added.php');
        $this->assertSame(['app'], array_values(array_diff(scandir($base), ['.', '..'])));
    }

    public function test_staged_copies_left_by_a_killed_swap_are_cleared(): void
    {
        $base = $this->root.'/app';
        $web = $this->root.'/web';
        foreach (['vendor', 'vendor.incoming-0a1b2c3d', 'vendor.outgoing-0a1b2c3d', 'app.incoming-11112222', 'config.outgoing-33334444', 'config.incoming-33334444', 'notes.incoming-txt'] as $dir) {
            File::ensureDirectoryExists("{$base}/{$dir}");
            File::put("{$base}/{$dir}/marker", $dir);
        }
        File::ensureDirectoryExists($web.'/build.incoming-55556666');
        File::ensureDirectoryExists($web.'/build');

        $removed = (new FileUpdateService($base, $web, $this->root.'/temp'))->removeStagedCopies();

        // Killed between moving config/ aside and moving the new one in:
        // the original goes back, it is never deleted.
        $this->assertSame('config.outgoing-33334444', File::get($base.'/config/marker'));
        $this->assertSame('vendor', File::get($base.'/vendor/marker'));
        $left = array_values(array_diff(scandir($base), ['.', '..']));
        sort($left);
        $this->assertSame(['config', 'notes.incoming-txt', 'vendor'], $left);
        $this->assertSame(['build'], array_values(array_diff(scandir($web), ['.', '..'])));
        $this->assertContains('vendor.incoming-0a1b2c3d', $removed);
        $this->assertNotContains('notes.incoming-txt', $removed);
    }
}
