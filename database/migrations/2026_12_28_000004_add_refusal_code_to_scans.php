<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A machine-readable reason for some refused scans (such as
 * "serial_required"), so the station can offer what fits that refusal and a
 * retried scan gets the same answer.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('scans', function (Blueprint $table) {
            $table->string('refusal_code', 32)->nullable()->after('message');
        });
    }

    public function down(): void
    {
        Schema::table('scans', function (Blueprint $table) {
            $table->dropColumn('refusal_code');
        });
    }
};
