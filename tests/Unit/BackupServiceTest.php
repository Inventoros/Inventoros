<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\Update\BackupService;
use Illuminate\Support\Facades\File;
use Tests\TestCase;
use ZipArchive;

final class BackupServiceTest extends TestCase
{
    private string $root;

    private string $base;

    private string $backupDir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->root = storage_path('app/testing/backup_'.uniqid());
        $this->base = $this->root.'/base';
        $this->backupDir = $this->base.'/storage/app/backups';

        // A minimal fake app tree to back up.
        File::makeDirectory($this->base.'/app', 0755, true, true);
        File::put($this->base.'/app/Foo.php', '<?php // foo');

        // A pre-existing backup living inside the backup dir. Backing up
        // "storage" must NOT recurse into it, or every backup would embed all
        // prior backups and grow without bound.
        File::makeDirectory($this->backupDir, 0755, true, true);
        File::put($this->backupDir.'/backup_old.zip', 'PRIOR-BACKUP-CONTENT');
    }

    protected function tearDown(): void
    {
        File::deleteDirectory(storage_path('app/testing'));

        parent::tearDown();
    }

    private function service(): BackupService
    {
        return new class($this->backupDir, $this->base) extends BackupService
        {
            public function __construct(string $backupPath, private string $fakeBase)
            {
                parent::__construct($backupPath);
            }

            protected function basePath(): string
            {
                return $this->fakeBase;
            }

            protected function itemsToBackup(): array
            {
                return ['app', 'storage'];
            }

            protected function backupDatabase(string $outputBase): ?array
            {
                File::put($outputBase.'.sql', '-- fake dump');

                return ['driver' => 'sqlite', 'method' => 'php-dump', 'path' => $outputBase.'.sql', 'file' => 'database.sql'];
            }
        };
    }

    public function test_backup_excludes_prior_backups_folds_in_the_db_dump_and_cleans_up(): void
    {
        $zipPath = $this->service()->createBackup();

        $zip = new ZipArchive;
        $this->assertTrue($zip->open($zipPath) === true);
        $names = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $names[] = $zip->getNameIndex($i);
        }
        $zip->close();

        // The app tree is captured.
        $this->assertContains('app/Foo.php', $names);

        // The database dump is folded INTO the archive so a restore can import
        // it (previously it was written next to the zip and never included).
        $this->assertContains('database.sql', $names);

        // Prior backups are not recursively embedded.
        foreach ($names as $name) {
            $this->assertStringNotContainsString('backup_old.zip', $name);
        }

        // The loose dump is removed once it is inside the archive.
        $this->assertSame([], glob($this->backupDir.'/*.sql'));
    }

    public function test_backup_skips_files_that_resolve_to_no_real_path(): void
    {
        // A broken symlink resolves getRealPath() to false. The backup must
        // skip it rather than passing false to the string-typed exclusion
        // check and aborting the entire backup with a TypeError.
        $link = $this->base.'/app/broken-link';
        if (@symlink($this->base.'/app/does-not-exist', $link) === false) {
            $this->markTestSkipped('Symlinks are not supported in this environment.');
        }

        $zipPath = $this->service()->createBackup();

        $this->assertFileExists($zipPath);

        $zip = new ZipArchive;
        $zip->open($zipPath);
        $names = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $names[] = $zip->getNameIndex($i);
        }
        $zip->close();

        // The valid file is still captured; the backup did not abort.
        $this->assertContains('app/Foo.php', $names);
    }

    public function test_backup_leaves_out_update_temp_files_and_regenerable_storage(): void
    {
        $files = [
            'storage/app/temp/update_1700000000_abcd1234.zip' => 'downloaded package',
            'storage/app/temp/extracted_1700000000/inventoros/VERSION' => '2.5.0',
            'storage/framework/cache/data/ab/cd/abcdef' => 'cached value',
            'storage/framework/sessions/session-id' => 'session payload',
            'storage/framework/views/compiled.php' => '<?php // compiled view',
            // Kept: user data, logs, and the folders' near namesakes.
            'storage/app/uploads/invoice.pdf' => 'user upload',
            'storage/app/temporary-notes.txt' => 'not the temp folder',
            'storage/logs/laravel.log' => 'log line',
            'storage/framework/down' => '{"retry":60}',
        ];

        foreach ($files as $path => $contents) {
            File::ensureDirectoryExists(dirname($this->base.'/'.$path));
            File::put($this->base.'/'.$path, $contents);
        }

        $zip = new ZipArchive;
        $this->assertTrue($zip->open($this->service()->createBackup()) === true);
        $names = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $names[] = $zip->getNameIndex($i);
        }
        $zip->close();

        foreach (['storage/app/temp/', 'storage/framework/cache/', 'storage/framework/sessions/', 'storage/framework/views/'] as $excluded) {
            foreach ($names as $name) {
                $this->assertStringStartsNotWith($excluded, $name);
            }
        }

        $this->assertContains('storage/app/uploads/invoice.pdf', $names);
        $this->assertContains('storage/app/temporary-notes.txt', $names);
        $this->assertContains('storage/logs/laravel.log', $names);
        $this->assertContains('storage/framework/down', $names);
    }

    public function test_restore_refuses_a_legacy_mysql_dump_on_another_driver(): void
    {
        // A manifest-less backup with database.sql came from mysqldump. On a
        // SQLite install that dump cannot be replayed, and silently skipping
        // it would report a restore that never touched the data.
        config(['database.connections.legacy_probe' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
        config(['database.default' => 'legacy_probe']);

        $dir = $this->root.'/extract';
        File::makeDirectory($dir, 0755, true, true);
        File::put($dir.'/database.sql', '-- dump');

        $this->expectException(\RuntimeException::class);
        (new BackupService($this->backupDir))->restoreDatabase($dir);
    }

    /**
     * @return list<string>
     */
    private function archiveNames(string $zipPath): array
    {
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($zipPath) === true);
        $names = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $names[] = $zip->getNameIndex($i);
        }
        $zip->close();

        return $names;
    }

    public function test_a_pre_update_backup_is_marked_and_leaves_out_logs_and_exports(): void
    {
        foreach ([
            'storage/logs/laravel.log' => 'log line',
            'storage/app/private/exports/export.csv' => 'a,b',
            'storage/app/uploads/invoice.pdf' => 'user upload',
        ] as $path => $contents) {
            File::ensureDirectoryExists(dirname($this->base.'/'.$path));
            File::put($this->base.'/'.$path, $contents);
        }

        $preUpdate = $this->service()->createBackup(preUpdate: true);
        $this->assertMatchesRegularExpression('/^backup_pre-update_[0-9_-]+\.zip$/', basename($preUpdate));
        $names = $this->archiveNames($preUpdate);
        $this->assertContains('storage/app/uploads/invoice.pdf', $names);
        $this->assertNotContains('storage/logs/laravel.log', $names);
        $this->assertNotContains('storage/app/private/exports/export.csv', $names);

        $zip = new ZipArchive;
        $zip->open($preUpdate);
        $this->assertTrue(json_decode((string) $zip->getFromName(BackupService::MANIFEST), true)['pre_update'] ?? false);
        $zip->close();

        // A backup taken by hand keeps everything, and is not marked.
        $this->travel(2)->seconds();
        $manual = $this->service()->createBackup();
        $this->assertStringStartsNotWith('backup_pre-update_', basename($manual));
        $this->assertContains('storage/logs/laravel.log', $this->archiveNames($manual));
    }

    /**
     * Archives named like the updater's, oldest first.
     *
     * @param  list<string>  $names
     */
    private function archives(array $names): void
    {
        File::delete($this->backupDir.'/backup_old.zip');
        $time = time() - 3600;

        foreach ($names as $name) {
            File::put($this->backupDir.'/'.$name, 'zip');
            touch($this->backupDir.'/'.$name, $time += 60);
        }
    }

    /**
     * @return list<string>
     */
    private function remaining(): array
    {
        $names = array_map('basename', File::glob($this->backupDir.'/*.zip'));
        sort($names);

        return $names;
    }

    public function test_only_the_newest_pre_update_backups_are_kept_and_manual_ones_are_never_pruned(): void
    {
        $this->archives([
            'backup_pre-update_2026-01-01_000000.zip',
            'backup_2026-01-02_000000.zip',
            'backup_pre-update_2026-01-03_000000.zip',
            'backup_pre-update_2026-01-04_000000.zip',
            'backup_pre-update_2026-01-05_000000.zip',
            'backup_pre-update_2026-01-06_000000.zip',
            'backup_2026-01-07_000000.zip',
        ]);

        $deleted = $this->service()->prunePreUpdateBackups(3);

        $this->assertSame(['backup_pre-update_2026-01-01_000000.zip', 'backup_pre-update_2026-01-03_000000.zip'], $deleted);
        $this->assertSame([
            'backup_2026-01-02_000000.zip',
            'backup_2026-01-07_000000.zip',
            'backup_pre-update_2026-01-04_000000.zip',
            'backup_pre-update_2026-01-05_000000.zip',
            'backup_pre-update_2026-01-06_000000.zip',
        ], $this->remaining());
    }

    public function test_a_protected_backup_survives_even_when_it_is_the_oldest(): void
    {
        $this->archives([
            'backup_pre-update_2026-01-01_000000.zip',
            'backup_pre-update_2026-01-03_000000.zip',
            'backup_pre-update_2026-01-04_000000.zip',
            'backup_pre-update_2026-01-05_000000.zip',
        ]);

        $this->service()->prunePreUpdateBackups(2, [$this->backupDir.'/backup_pre-update_2026-01-01_000000.zip']);

        $this->assertSame([
            'backup_pre-update_2026-01-01_000000.zip',
            'backup_pre-update_2026-01-04_000000.zip',
            'backup_pre-update_2026-01-05_000000.zip',
        ], $this->remaining());
    }

    public function test_at_least_two_pre_update_backups_are_always_kept(): void
    {
        $this->archives([
            'backup_pre-update_2026-01-01_000000.zip',
            'backup_pre-update_2026-01-03_000000.zip',
            'backup_pre-update_2026-01-04_000000.zip',
        ]);

        $this->service()->prunePreUpdateBackups(0);

        $this->assertSame([
            'backup_pre-update_2026-01-03_000000.zip',
            'backup_pre-update_2026-01-04_000000.zip',
        ], $this->remaining());
    }

    public function test_stray_database_dumps_older_than_a_day_without_an_archive_are_removed(): void
    {
        // A request killed after the dump but before the archive was written
        // left the database behind unencrypted and unlisted.
        $old = time() - 2 * 86400;
        $stray = $this->backupDir.'/database_2026-01-01_000000.sql';
        $straySnapshot = $this->backupDir.'/database_2026-01-02_000000.sqlite';
        $archived = $this->backupDir.'/database_2026-01-03_000000.sql';
        $fresh = $this->backupDir.'/database_2026-01-04_000000.sql';
        $other = $this->backupDir.'/notes.sql';
        foreach ([$stray, $straySnapshot, $archived, $fresh, $other] as $file) {
            File::put($file, 'dump');
        }
        File::put($this->backupDir.'/backup_2026-01-03_000000.zip', 'archive');
        foreach ([$stray, $straySnapshot, $archived, $other] as $file) {
            touch($file, $old);
        }

        $removed = $this->service()->removeStrayDatabaseDumps(86400);

        $this->assertEqualsCanonicalizing(['database_2026-01-01_000000.sql', 'database_2026-01-02_000000.sqlite'], $removed);
        $this->assertFileDoesNotExist($stray);
        $this->assertFileDoesNotExist($straySnapshot);
        $this->assertFileExists($archived);
        $this->assertFileExists($fresh);
        $this->assertFileExists($other);
    }
}
