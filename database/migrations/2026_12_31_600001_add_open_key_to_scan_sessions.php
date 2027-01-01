<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * One open session per user, workflow and document. `open_key` is set while
 * a session is open and cleared when it closes (ScanSession::saving), and a
 * unique index over it stops two concurrent opens of the same document from
 * both creating a session. Closed sessions hold NULL, which every supported
 * database lets repeat in a unique index.
 */
return new class extends Migration
{
    private const NAME = 'scan_sessions_org_open_key_uq';

    public function up(): void
    {
        if (! Schema::hasColumn('scan_sessions', 'open_key')) {
            Schema::table('scan_sessions', fn (Blueprint $table) => $table->string('open_key', 120)->nullable()->after('status'));
        }

        // Key the open sessions already there, newest first: the station
        // resumes the newest, so an older duplicate stays open but unkeyed.
        $taken = [];
        DB::table('scan_sessions')
            ->where('status', 'open')
            ->whereNotNull('user_id')
            ->select(['id', 'organization_id', 'user_id', 'workflow', 'reference_type', 'reference_id'])
            ->chunkByIdDesc(500, function ($rows) use (&$taken): void {
                foreach ($rows as $row) {
                    $key = implode('|', [$row->user_id, $row->workflow, $row->reference_type ?? '', $row->reference_id ?? '']);
                    if (isset($taken[$row->organization_id][$key])) {
                        continue;
                    }
                    $taken[$row->organization_id][$key] = true;
                    DB::table('scan_sessions')->where('id', $row->id)->update(['open_key' => $key]);
                }
            });

        if (! Schema::hasIndex('scan_sessions', self::NAME)) {
            Schema::table('scan_sessions', fn (Blueprint $table) => $table->unique(['organization_id', 'open_key'], self::NAME));
        }
    }

    public function down(): void
    {
        if (Schema::hasIndex('scan_sessions', self::NAME)) {
            Schema::table('scan_sessions', fn (Blueprint $table) => $table->dropUnique(self::NAME));
        }

        if (Schema::hasColumn('scan_sessions', 'open_key')) {
            Schema::table('scan_sessions', fn (Blueprint $table) => $table->dropColumn('open_key'));
        }
    }
};
