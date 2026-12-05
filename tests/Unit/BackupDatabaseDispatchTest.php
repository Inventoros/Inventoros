<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\Update\BackupService;
use App\Services\Update\DatabaseBackupFailedException;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\TestCase;
use ZipArchive;

/**
 * Driver dispatch for database backups/restores, exercised through the
 * runCommand()/canExec()/phpDump() seams so no real mysqldump/pg_dump or
 * remote database is needed.
 */
final class BackupDatabaseDispatchTest extends TestCase
{
    private string $root;

    private string $backupDir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->root = storage_path('app/testing/dispatch_'.uniqid());
        $this->backupDir = $this->root.'/backups';
        File::makeDirectory($this->backupDir, 0755, true, true);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory(storage_path('app/testing'));
        putenv('PGPASSWORD');
        putenv('MYSQL_PWD');

        parent::tearDown();
    }

    private function usePgsql(): void
    {
        config([
            'database.default' => 'pgsql',
            'database.connections.pgsql' => [
                'driver' => 'pgsql',
                'username' => 'pguser',
                'password' => 'pg-s3cret',
                'host' => 'db.internal',
                'port' => '5433',
                'database' => 'inventoros',
            ],
        ]);
        DB::purge(config('database.default'));
    }

    private function useMysql(): void
    {
        config([
            'database.default' => 'mysql',
            'database.connections.mysql' => [
                'driver' => 'mysql',
                'username' => 'dbuser',
                'password' => 'my-s3cret',
                'host' => '127.0.0.1',
                'port' => '3306',
                'database' => 'inventoros',
            ],
        ]);
        DB::purge(config('database.default'));
    }

    /**
     * A service whose external effects are all captured: shell commands,
     * exec availability and the pure-PHP dumper.
     */
    private function fakeService(bool $canExec = true, int $exitCode = 0, bool $phpDumpWorks = true): BackupService
    {
        return new class($this->backupDir, $canExec, $exitCode, $phpDumpWorks) extends BackupService
        {
            /** @var array<int, array{command: string, pgpassword: string|false, mysqlpwd: string|false}> */
            public array $commands = [];

            public int $phpDumps = 0;

            public int $phpRestores = 0;

            /** @var list<string> */
            public array $currentTables = [];

            /** @var list<list<string>> */
            public array $dropped = [];

            public ?string $clearSql = null;

            public string $serverVersion = '17.2';

            protected function serverVersion(Connection $connection): string
            {
                return $this->serverVersion;
            }

            public function __construct(string $dir, private bool $execOk, private int $exitCode, private bool $phpDumpWorks)
            {
                parent::__construct($dir);
            }

            protected function basePath(): string
            {
                return $this->getBackupPath().'/../base';
            }

            protected function itemsToBackup(): array
            {
                return [];
            }

            protected function canExec(): bool
            {
                return $this->execOk;
            }

            protected function runCommand(string $command): int
            {
                $this->commands[] = [
                    'command' => $command,
                    'pgpassword' => getenv('PGPASSWORD'),
                    'mysqlpwd' => getenv('MYSQL_PWD'),
                ];

                if (preg_match("/--file=(?:'|\")?([^'\" ]*clear-database\.sql)/", $command, $m)) {
                    $this->clearSql = File::get($m[1]);
                }

                // Simulate the dump tool writing its output file.
                if ($this->exitCode === 0 && str_starts_with($command, 'pg_dump ') && preg_match("/--file=('[^']+'|\"[^\"]+\")/", $command, $m)) {
                    File::put(trim($m[1], "'\""), '-- native dump');
                }
                if ($this->exitCode === 0 && preg_match("/ > ('[^']+'|\"[^\"]+\")$/", $command, $m)) {
                    File::put(trim($m[1], "'\""), '-- native dump');
                }

                return $this->exitCode;
            }

            protected function tableNames(Connection $connection): array
            {
                return $this->currentTables;
            }

            protected function pgsqlSchema(Connection $connection): string
            {
                return 'app';
            }

            protected function dropMysqlTables(Connection $connection, array $tables): void
            {
                $this->dropped[] = $tables;
            }

            protected function phpDump(string $outputPath): void
            {
                $this->phpDumps++;

                if (! $this->phpDumpWorks) {
                    throw new \RuntimeException('connection refused');
                }

                File::put($outputPath, '-- php dump');
            }

            protected function phpRestore(string $sqlPath): void
            {
                $this->phpRestores++;
            }
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function manifestOf(string $zipPath): array
    {
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($zipPath) === true);
        $manifest = json_decode((string) $zip->getFromName('backup-manifest.json'), true);
        $zip->close();

        return $manifest;
    }

    public function test_pgsql_backup_uses_pg_dump_with_the_password_in_the_environment(): void
    {
        $this->usePgsql();
        $service = $this->fakeService();

        $zip = $service->createBackup();

        $this->assertSame('pg_dump', $service->lastDatabaseBackupMethod());
        $this->assertCount(1, $service->commands);
        $run = $service->commands[0];
        $this->assertStringStartsWith('pg_dump ', $run['command']);
        $this->assertStringContainsString('db.internal', $run['command']);
        $this->assertStringContainsString('5433', $run['command']);
        $this->assertStringNotContainsString('pg-s3cret', $run['command']);
        $this->assertSame('pg-s3cret', $run['pgpassword']);
        $this->assertFalse(getenv('PGPASSWORD'));
        $this->assertSame(0, $service->phpDumps);

        $manifest = $this->manifestOf($zip);
        $this->assertSame('pgsql', $manifest['database']['driver']);
        $this->assertSame('pg_dump', $manifest['database']['method']);
        $this->assertSame('database.sql', $manifest['database']['file']);
    }

    public function test_mysql_backup_uses_mysqldump_with_the_password_in_the_environment(): void
    {
        $this->useMysql();
        $service = $this->fakeService();

        $service->createBackup();

        $this->assertSame('mysqldump', $service->lastDatabaseBackupMethod());
        $run = $service->commands[0];
        $this->assertStringStartsWith('mysqldump ', $run['command']);
        $this->assertStringNotContainsString('my-s3cret', $run['command']);
        $this->assertSame('my-s3cret', $run['mysqlpwd']);
    }

    public function test_falls_back_to_the_php_dump_when_the_dump_binary_fails(): void
    {
        $this->usePgsql();
        $service = $this->fakeService(exitCode: 127);

        $zip = $service->createBackup();

        $this->assertSame('php-dump', $service->lastDatabaseBackupMethod());
        $this->assertSame(1, $service->phpDumps);
        $this->assertSame('php-dump', $this->manifestOf($zip)['database']['method']);
    }

    public function test_falls_back_to_the_php_dump_when_exec_is_unavailable(): void
    {
        $this->useMysql();
        $service = $this->fakeService(canExec: false);

        $service->createBackup();

        $this->assertSame([], $service->commands);
        $this->assertSame('php-dump', $service->lastDatabaseBackupMethod());
    }

    public function test_backup_fails_loudly_when_no_database_backup_could_be_made(): void
    {
        $this->usePgsql();
        $service = $this->fakeService(canExec: false, phpDumpWorks: false);

        try {
            $service->createBackup();
            $this->fail('Expected the backup to refuse to proceed without a database dump.');
        } catch (DatabaseBackupFailedException $e) {
            $this->assertStringContainsString('INVENTOROS_UPDATE_ALLOW_NO_DB_BACKUP', $e->getMessage());
        }

        // No half-made archive is left behind to be mistaken for a good backup.
        $this->assertSame([], glob($this->backupDir.'/*.zip'));
    }

    public function test_the_override_allows_a_files_only_backup(): void
    {
        $this->usePgsql();
        config(['update.allow_missing_database_backup' => true]);
        $service = $this->fakeService(canExec: false, phpDumpWorks: false);

        $zip = $service->createBackup();

        $this->assertFileExists($zip);
        $this->assertSame('none', $service->lastDatabaseBackupMethod());
        $this->assertNull($this->manifestOf($zip)['database']);
    }

    public function test_pgsql_restore_uses_psql_for_a_pg_dump_backup(): void
    {
        $this->usePgsql();
        $service = $this->fakeService();
        $extract = $this->extracted(['driver' => 'pgsql', 'method' => 'pg_dump', 'file' => 'database.sql']);

        $this->assertSame('pg_dump', $service->restoreDatabase($extract));

        $run = $service->commands[0];
        $this->assertStringStartsWith('psql ', $run['command']);
        $this->assertStringContainsString('ON_ERROR_STOP=1', $run['command']);
        $this->assertStringContainsString('--single-transaction', $run['command']);
        $this->assertStringNotContainsString('pg-s3cret', $run['command']);
        $this->assertSame('pg-s3cret', $run['pgpassword']);
    }

    public function test_mysql_restore_uses_the_mysql_client_for_a_mysqldump_backup(): void
    {
        $this->useMysql();
        $service = $this->fakeService();
        $extract = $this->extracted(['driver' => 'mysql', 'method' => 'mysqldump', 'file' => 'database.sql']);

        $this->assertSame('mysqldump', $service->restoreDatabase($extract));
        $this->assertStringStartsWith('mysql ', $service->commands[0]['command']);
    }

    public function test_pgsql_restore_clears_the_current_tables_in_the_same_transaction(): void
    {
        $this->usePgsql();
        $service = $this->fakeService();
        $service->currentTables = ['users', 'organization_invitations', 'odd"name'];
        $extract = $this->extracted(
            ['driver' => 'pgsql', 'method' => 'pg_dump', 'file' => 'database.sql'],
            "-- dump\nCREATE TABLE public.users (\n    id bigint NOT NULL\n);\n-- PostgreSQL database dump complete\n\n\\unrestrict abc\n",
        );

        $service->restoreDatabase($extract);

        // Both files go to one psql run, so --single-transaction covers the
        // drop too: a dump that fails to load leaves the tables in place.
        $this->assertCount(1, $service->commands);
        $command = $service->commands[0]['command'];
        $this->assertStringContainsString('--single-transaction', $command);
        $this->assertMatchesRegularExpression('/--file=\S*clear-database\.sql\S* --file=\S*database\.sql/', $command);
        $this->assertSame(
            'DROP TABLE IF EXISTS "app"."users", "app"."organization_invitations", "app"."odd""name" CASCADE;',
            trim((string) $service->clearSql),
        );
        $this->assertFileDoesNotExist($extract.'/clear-database.sql');
    }

    public function test_a_setting_an_older_postgresql_server_does_not_know_is_left_out(): void
    {
        $this->usePgsql();
        $dump = "-- dump\nSET statement_timeout = 0;\nSET transaction_timeout = 0;\nCREATE TABLE public.users (\n);\n";

        foreach (['16.4' => false, '17.2' => true] as $version => $kept) {
            $service = $this->fakeService();
            $service->serverVersion = (string) $version;
            $extract = $this->extracted(['driver' => 'pgsql', 'method' => 'pg_dump', 'file' => 'database.sql'], $dump);

            $service->restoreDatabase($extract);

            $restored = File::get($extract.'/database.sql');
            $this->assertSame($kept, preg_match('/^SET transaction_timeout/m', $restored) === 1, (string) $version);
            $this->assertMatchesRegularExpression('/^SET statement_timeout = 0;$/m', $restored);
            $this->assertMatchesRegularExpression('/^CREATE TABLE public\.users/m', $restored);
        }
    }

    public function test_mysql_restore_drops_only_the_tables_missing_from_the_dump(): void
    {
        $this->useMysql();
        $service = $this->fakeService();
        $service->currentTables = ['users', 'Products', 'organization_invitations'];
        $extract = $this->extracted(
            ['driver' => 'mysql', 'method' => 'mysqldump', 'file' => 'database.sql'],
            "CREATE TABLE `users` (\n  `id` bigint\n);\nINSERT INTO `users` VALUES (1);\nCREATE TABLE `products` (\n  `id` bigint\n);\n-- Dump completed on 2026-12-01  1:02:03\n",
        );

        $service->restoreDatabase($extract);

        $this->assertSame([['organization_invitations']], $service->dropped);
        $this->assertStringStartsWith('mysql ', $service->commands[0]['command']);
    }

    public function test_table_names_are_only_read_at_the_start_of_a_line(): void
    {
        $this->useMysql();
        $service = $this->fakeService();
        $service->currentTables = ['users', 'notes'];
        // A long row that mentions a statement must not count as a table,
        // wherever a read of the file happens to split it.
        $row = str_repeat('x', 8191 - strlen('INSERT INTO `users` VALUES ('));
        $extract = $this->extracted(
            ['driver' => 'mysql', 'method' => 'mysqldump', 'file' => 'database.sql'],
            "CREATE TABLE `users` (\n);\nINSERT INTO `users` VALUES ({$row}CREATE TABLE `notes` (');\n-- Dump completed\n",
        );

        $service->restoreDatabase($extract);

        $this->assertSame([['notes']], $service->dropped);
    }

    public function test_mysql_drops_nothing_when_the_dump_did_not_load(): void
    {
        $this->useMysql();
        $service = $this->fakeService(exitCode: 127);
        $service->currentTables = ['users', 'organization_invitations'];
        $extract = $this->extracted(
            ['driver' => 'mysql', 'method' => 'mysqldump', 'file' => 'database.sql'],
            "CREATE TABLE `users` (\n);\n-- Dump completed\n",
        );

        try {
            $service->restoreDatabase($extract);
            $this->fail('Expected the failed client to be reported.');
        } catch (\RuntimeException) {
            $this->assertSame([], $service->dropped);
        }
    }

    public function test_restore_drops_nothing_for_a_dump_that_was_cut_off(): void
    {
        foreach (['mysql' => ['mysqldump', '`users`'], 'pgsql' => ['pg_dump', 'public.users']] as $driver => [$method, $table]) {
            $driver === 'mysql' ? $this->useMysql() : $this->usePgsql();
            $service = $this->fakeService();
            $service->currentTables = ['users', 'orders'];

            $service->restoreDatabase($this->extracted(
                ['driver' => $driver, 'method' => $method, 'file' => 'database.sql'],
                "CREATE TABLE {$table} (\n);\n",
            ));

            $this->assertSame([], $service->dropped, $driver);
            $this->assertNull($service->clearSql, $driver);
        }
    }

    public function test_mysql_keeps_a_table_that_existed_at_backup_time_but_is_not_in_the_dump(): void
    {
        // my.cnf can tell mysqldump to skip a table.
        $this->useMysql();
        $service = $this->fakeService();
        $service->currentTables = ['users', 'activity_logs', 'organization_invitations'];
        $extract = $this->extracted(
            ['driver' => 'mysql', 'method' => 'mysqldump', 'file' => 'database.sql', 'tables' => ['users', 'activity_logs']],
            "CREATE TABLE `users` (\n);\n-- Dump completed\n",
        );

        $service->restoreDatabase($extract);

        $this->assertSame([['organization_invitations']], $service->dropped);
    }

    public function test_the_manifest_lists_the_tables_there_were(): void
    {
        $this->useMysql();
        $service = $this->fakeService();
        $service->currentTables = ['users', 'orders'];

        $this->assertSame(['users', 'orders'], $this->manifestOf($service->createBackup())['database']['tables']);
    }

    public function test_restore_drops_nothing_when_the_dump_names_no_tables(): void
    {
        foreach (['mysql' => 'mysqldump', 'pgsql' => 'pg_dump'] as $driver => $method) {
            $driver === 'mysql' ? $this->useMysql() : $this->usePgsql();
            $service = $this->fakeService();
            $service->currentTables = ['users'];

            $service->restoreDatabase($this->extracted(['driver' => $driver, 'method' => $method, 'file' => 'database.sql']));

            $this->assertSame([], $service->dropped);
            $this->assertNull($service->clearSql);
        }
    }

    public function test_legacy_backup_without_a_manifest_is_restored_as_a_mysqldump(): void
    {
        $this->useMysql();
        $service = $this->fakeService();
        $extract = $this->extracted(null);

        $this->assertSame('mysqldump', $service->restoreDatabase($extract));
    }

    public function test_php_dump_backups_are_restored_in_php(): void
    {
        $this->usePgsql();
        $service = $this->fakeService();
        $extract = $this->extracted(['driver' => 'pgsql', 'method' => 'php-dump', 'file' => 'database.sql']);

        $this->assertSame('php-dump', $service->restoreDatabase($extract));
        $this->assertSame(1, $service->phpRestores);
        $this->assertSame([], $service->commands);
    }

    public function test_restore_fails_loudly_when_the_client_binary_fails(): void
    {
        $this->usePgsql();
        $service = $this->fakeService(exitCode: 3);
        $extract = $this->extracted(['driver' => 'pgsql', 'method' => 'pg_dump', 'file' => 'database.sql']);

        $this->expectException(\RuntimeException::class);
        $service->restoreDatabase($extract);
    }

    public function test_restore_refuses_a_backup_from_a_different_driver(): void
    {
        $this->usePgsql();
        $service = $this->fakeService();
        $extract = $this->extracted(['driver' => 'mysql', 'method' => 'mysqldump', 'file' => 'database.sql']);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('mysql');
        $service->restoreDatabase($extract);
    }

    public function test_restore_returns_null_when_the_backup_has_no_database(): void
    {
        $this->usePgsql();
        $dir = $this->root.'/extract_empty';
        File::makeDirectory($dir, 0755, true, true);

        $this->assertNull($this->fakeService()->restoreDatabase($dir));
    }

    /**
     * @param  array<string, string>|null  $database  Manifest database block; null writes a legacy (manifest-less) backup
     */
    private function extracted(?array $database, string $dump = '-- dump'): string
    {
        $dir = $this->root.'/extract_'.uniqid();
        File::makeDirectory($dir, 0755, true, true);
        File::put($dir.'/database.sql', $dump);

        if ($database !== null) {
            File::put($dir.'/backup-manifest.json', json_encode(['format' => 1, 'database' => $database]));
        }

        return $dir;
    }
}
