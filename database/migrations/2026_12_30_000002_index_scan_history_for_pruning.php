<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Indexes for scan:prune-history, which looks for scans by age alone and
 * for closed sessions by status and age, across every organization.
 */
return new class extends Migration
{
    private const SCANS = 'scans_created_idx';

    private const SESSIONS = 'scan_sessions_status_updated_idx';

    public function up(): void
    {
        if (! Schema::hasIndex('scans', self::SCANS)) {
            Schema::table('scans', fn (Blueprint $table) => $table->index(['created_at'], self::SCANS));
        }

        if (! Schema::hasIndex('scan_sessions', self::SESSIONS)) {
            Schema::table('scan_sessions', fn (Blueprint $table) => $table->index(['status', 'updated_at'], self::SESSIONS));
        }
    }

    public function down(): void
    {
        if (Schema::hasIndex('scans', self::SCANS)) {
            Schema::table('scans', fn (Blueprint $table) => $table->dropIndex(self::SCANS));
        }

        if (Schema::hasIndex('scan_sessions', self::SESSIONS)) {
            Schema::table('scan_sessions', fn (Blueprint $table) => $table->dropIndex(self::SESSIONS));
        }
    }
};
