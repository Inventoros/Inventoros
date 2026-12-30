<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Delete expired rows of the database cache store and its lock table.
 *
 * The database store removes an expired entry only when that key is read
 * again, so keys that are never read again (rate limiter hits, one-off
 * lookups) stay for ever. Rows go in batches by key, so a first run over a
 * large table never holds one long lock on it. Nothing to do when no table
 * of the database store exists (another cache store is in use).
 */
final class PruneExpiredCacheRowsCommand extends Command
{
    protected $signature = 'cache:prune-expired-rows';

    protected $description = 'Delete expired rows from the database cache and cache lock tables';

    /** Below SQLite's 999 bound parameters before 3.32 (still shipped by some hosts). */
    private const BATCH = 500;

    public function handle(): int
    {
        $store = (array) config('cache.stores.database', []);
        $connection = $store['connection'] ?? null;
        $table = (string) ($store['table'] ?? 'cache');
        $lockConnection = $store['lock_connection'] ?? $connection;
        $lockTable = (string) ($store['lock_table'] ?? 'cache_locks');

        $deleted = $this->prune($connection, $table) + $this->prune($lockConnection, $lockTable);

        $this->info("Deleted {$deleted} expired cache ".($deleted === 1 ? 'row' : 'rows').'.');

        return self::SUCCESS;
    }

    private function prune(?string $connection, string $table): int
    {
        if (! Schema::connection($connection)->hasTable($table)) {
            return 0;
        }

        $db = DB::connection($connection);
        $now = time();
        $deleted = 0;

        do {
            $keys = $db->table($table)
                ->where('expiration', '<', $now)
                ->orderBy('key')
                ->limit(self::BATCH)
                ->pluck('key')
                ->all();

            if ($keys === []) {
                break;
            }

            $deleted += $db->table($table)->whereIn('key', $keys)->where('expiration', '<', $now)->delete();
        } while (count($keys) === self::BATCH);

        return $deleted;
    }
}
