<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * cache:prune-expired-rows looks for rows of the database cache and lock
 * tables by expiration alone, in batches.
 */
return new class extends Migration
{
    private const INDEXES = [
        'cache' => 'cache_expiration_idx',
        'cache_locks' => 'cache_locks_expiration_idx',
    ];

    public function up(): void
    {
        foreach (self::INDEXES as $table => $index) {
            if (Schema::hasTable($table) && ! Schema::hasIndex($table, ['expiration'])) {
                Schema::table($table, fn (Blueprint $blueprint) => $blueprint->index(['expiration'], $index));
            }
        }
    }

    public function down(): void
    {
        foreach (self::INDEXES as $table => $index) {
            if (Schema::hasTable($table) && Schema::hasIndex($table, $index)) {
                Schema::table($table, fn (Blueprint $blueprint) => $blueprint->dropIndex($index));
            }
        }
    }
};
