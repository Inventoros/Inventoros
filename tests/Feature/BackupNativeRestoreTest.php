<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\Update\BackupService;
use Illuminate\Database\Connection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * Rolling back a release that changed the schema, with the real command-line
 * tools: the update's own rollback and Admin > Updates > Restore both load the
 * old dump over the new schema.
 *
 * Needs a MySQL or PostgreSQL server and its client tools, so it runs on the
 * database legs of CI and is skipped elsewhere.
 */
final class BackupNativeRestoreTest extends TestCase
{
    private const TARGET_DB = 'inventoros_native_restore';

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();

        if (! in_array($this->driver(), ['mysql', 'mariadb', 'pgsql'], true)) {
            $this->markTestSkipped('Needs a MySQL or PostgreSQL server.');
        }

        $this->dir = storage_path('app/testing/native_'.uniqid());
        File::makeDirectory($this->dir, 0755, true, true);

        $this->admin('DROP DATABASE IF EXISTS '.self::TARGET_DB);
        $this->admin('CREATE DATABASE '.self::TARGET_DB);
        config(['database.connections.native_restore' => array_merge(
            config('database.connections.'.config('database.default')),
            ['database' => self::TARGET_DB],
        )]);
    }

    protected function tearDown(): void
    {
        if (isset($this->dir)) {
            DB::purge('native_restore');
            $this->admin('DROP DATABASE IF EXISTS '.self::TARGET_DB);
            File::deleteDirectory(storage_path('app/testing'));
        }

        parent::tearDown();
    }

    public function test_a_dump_loads_over_a_schema_that_gained_tables_and_foreign_keys(): void
    {
        $target = DB::connection('native_restore');
        $this->createOldSchema($target);
        $service = $this->service();
        $this->dumpOrSkip($service, $target);

        // What a release might add: a table pointing at an old one, and a
        // foreign key between two old tables.
        $schema = $target->getSchemaBuilder();
        $schema->create('invitations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('account_id')->constrained('accounts');
        });
        $schema->table('entries', function (Blueprint $table) {
            $table->foreign('account_id')->references('id')->on('accounts');
        });
        $target->table('invitations')->insert(['account_id' => 1]);
        $target->table('accounts')->where('id', 1)->update(['name' => 'changed']);

        $service->restoreDatabase($this->dir);

        DB::purge('native_restore');
        $target = DB::connection('native_restore');
        $this->assertSame(['accounts', 'entries'], $this->tables($target));
        $this->assertSame('original', $target->table('accounts')->value('name'));
        $this->assertSame(1, (int) $target->table('entries')->count());

        // The next update can run the same migrations again.
        $target->getSchemaBuilder()->create('invitations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('account_id')->constrained('accounts');
        });
        $this->assertContains('invitations', $this->tables($target));
    }

    public function test_tables_in_a_schema_of_their_own_are_replaced_and_others_left_alone(): void
    {
        if ($this->driver() !== 'pgsql') {
            $this->markTestSkipped('PostgreSQL schemas.');
        }

        config(['database.connections.native_restore.search_path' => 'inventoros']);
        $target = DB::connection('native_restore');
        $target->unprepared('CREATE SCHEMA inventoros');
        $this->createOldSchema($target);
        $service = $this->service();
        $this->dumpOrSkip($service, $target);

        $target->getSchemaBuilder()->create('invitations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('account_id')->constrained('accounts');
        });
        $target->unprepared('CREATE TABLE public.invitations (id int); INSERT INTO public.invitations VALUES (7)');

        $service->restoreDatabase($this->dir);

        DB::purge('native_restore');
        $target = DB::connection('native_restore');
        $this->assertSame(['accounts', 'entries'], $this->tables($target));
        $this->assertSame(7, (int) $target->scalar('select id from public.invitations'));
    }

    public function test_a_dump_that_does_not_load_leaves_the_postgresql_tables_in_place(): void
    {
        if ($this->driver() !== 'pgsql') {
            $this->markTestSkipped('MySQL cannot roll back DDL.');
        }

        $target = DB::connection('native_restore');
        $this->createOldSchema($target);
        $service = $this->service();
        $this->dumpOrSkip($service, $target);
        File::append($this->dir.'/database.sql', "\nSELECT * FROM no_such_table;\n");

        try {
            $service->restoreDatabase($this->dir);
            $this->fail('Expected the broken dump to be reported.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('psql', $e->getMessage());
        }

        $this->assertSame(['accounts', 'entries'], $this->tables($target));
        $this->assertSame('original', $target->table('accounts')->value('name'));
    }

    private function driver(): string
    {
        return DB::connection()->getDriverName();
    }

    /**
     * CREATE / DROP DATABASE on a connection of its own, outside any
     * transaction.
     */
    private function admin(string $sql): void
    {
        config(['database.connections.native_restore_admin' => config('database.connections.'.config('database.default'))]);
        DB::connection('native_restore_admin')->unprepared($sql);
        DB::purge('native_restore_admin');
    }

    private function createOldSchema(Connection $target): void
    {
        $schema = $target->getSchemaBuilder();
        $schema->create('accounts', function (Blueprint $table) {
            $table->id();
            $table->string('name');
        });
        $schema->create('entries', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('account_id');
        });
        $target->table('accounts')->insert(['name' => 'original']);
        $target->table('entries')->insert(['account_id' => 1]);
    }

    private function service(): BackupService
    {
        return new class($this->dir, 'native_restore') extends BackupService
        {
            /** @param array<string, mixed> $config */
            public function dumpTo(string $driver, array $config, string $path): void
            {
                $this->nativeDump($driver, $config, $path);
            }
        };
    }

    private function dumpOrSkip(BackupService $service, Connection $target): void
    {
        $driver = $this->driver() === 'pgsql' ? 'pgsql' : 'mysql';

        try {
            $service->dumpTo($driver, $target->getConfig(), $this->dir.'/database.sql');
        } catch (\RuntimeException $e) {
            $this->markTestSkipped('No usable database client: '.$e->getMessage());
        }

        File::put($this->dir.'/backup-manifest.json', (string) json_encode(['format' => 1, 'database' => [
            'driver' => $driver,
            'method' => $driver === 'pgsql' ? BackupService::METHOD_PG_DUMP : BackupService::METHOD_MYSQLDUMP,
            'file' => 'database.sql',
        ]]));
    }

    /**
     * @return list<string>
     */
    private function tables(Connection $connection): array
    {
        $schema = $connection->getSchemaBuilder();
        $tables = array_column($schema->getTables($schema->getCurrentSchemaName()), 'name');
        sort($tables);

        return $tables;
    }
}
