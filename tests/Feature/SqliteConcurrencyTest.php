<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\Update\BackupService;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * Two requests that each read and then write in one transaction. Under
 * DEFERRED transactions the second one's write could not wait for the first
 * and failed with "database is locked"; IMMEDIATE transactions with a busy
 * timeout make it wait instead, and WAL lets readers go on meanwhile.
 */
final class SqliteConcurrencyTest extends TestCase
{
    private string $directory;

    private string $database;

    protected function setUp(): void
    {
        parent::setUp();

        $this->directory = storage_path('app/testing-sqlite-'.uniqid());
        File::ensureDirectoryExists($this->directory);
        $this->database = $this->directory.'/database.sqlite';
        touch($this->database);

        config(['database.connections.sqlite_file' => array_merge(
            config('database.connections.sqlite'),
            ['database' => $this->database, 'url' => null],
        )]);
    }

    protected function tearDown(): void
    {
        DB::purge('sqlite_file');
        File::deleteDirectory($this->directory);

        parent::tearDown();
    }

    public function test_the_sqlite_connection_defaults_to_wal_immediate_and_a_busy_timeout(): void
    {
        $config = config('database.connections.sqlite');

        $this->assertSame('IMMEDIATE', $config['transaction_mode']);
        $this->assertSame('wal', $config['journal_mode']);
        $this->assertSame(5000, (int) $config['busy_timeout']);
        $this->assertSame('normal', $config['synchronous']);
    }

    public function test_a_file_database_uses_write_ahead_logging(): void
    {
        $mode = DB::connection('sqlite_file')->selectOne('pragma journal_mode');

        $this->assertSame('wal', strtolower((string) array_values((array) $mode)[0]));
    }

    public function test_two_read_then_write_transactions_both_succeed(): void
    {
        $connection = DB::connection('sqlite_file');
        $connection->statement('create table counters (id integer primary key, value integer not null)');
        $connection->table('counters')->insert(['id' => 1, 'value' => 0]);

        // Another request: reads, writes, then holds its transaction open
        // for a second before committing.
        $other = <<<'PHP'
            $pdo = new PDO('sqlite:'.$argv[1]);
            $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            $pdo->exec('BEGIN');
            $value = (int) $pdo->query('select value from counters where id = 1')->fetchColumn();
            $pdo->exec('update counters set value = '.($value + 1).' where id = 1');
            fwrite(STDOUT, "locked\n");
            fflush(STDOUT);
            usleep(1000000);
            $pdo->exec('COMMIT');
            fwrite(STDOUT, "committed\n");
            PHP;

        $process = proc_open([PHP_BINARY, '-r', $other, $this->database], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $this->assertIsResource($process);
        // Read its errors only if it failed: reading them waits for it to exit.
        $locked = fgets($pipes[1]);
        if ($locked !== "locked\n") {
            $this->fail('The other request failed: '.stream_get_contents($pipes[2]));
        }

        try {
            $connection->transaction(function () use ($connection): void {
                $value = (int) $connection->table('counters')->where('id', 1)->value('value');
                $connection->table('counters')->where('id', 1)->update(['value' => $value + 1]);
            });
        } finally {
            $output = stream_get_contents($pipes[1]);
            $errors = stream_get_contents($pipes[2]);
            proc_close($process);
        }

        $this->assertSame("committed\n", $output, $errors);
        $this->assertSame(2, (int) $connection->table('counters')->where('id', 1)->value('value'));
    }

    public function test_the_file_copy_backup_includes_commits_still_in_the_write_ahead_log(): void
    {
        $connection = DB::connection('sqlite_file');
        $connection->statement('create table items (id integer primary key)');
        $connection->table('items')->insert([['id' => 1], ['id' => 2], ['id' => 3]]);
        $this->assertFileExists($this->database.'-wal');

        // VACUUM INTO refuses a file that is not empty, so the plain copy runs.
        $copy = $this->directory.'/copy.sqlite';
        file_put_contents($copy, 'in the way');

        $backups = new class($this->directory) extends BackupService
        {
            public function copy(Connection $connection, string $path): void
            {
                $this->sqliteSnapshot($connection, $path);
            }
        };
        $backups->copy($connection, $copy);

        $pdo = new \PDO('sqlite:'.$copy);
        $this->assertSame(3, (int) $pdo->query('select count(*) from items')->fetchColumn());
        $pdo = null;
    }
}
