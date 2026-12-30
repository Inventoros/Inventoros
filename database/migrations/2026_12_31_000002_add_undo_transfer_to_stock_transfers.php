<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The transfer that undid a reviewed scan station move at the station.
 * Rejecting that review must not move the goods back a second time, so the
 * decision refuses while this undo stands. Cleared, never cascaded, if the
 * undo transfer is deleted.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stock_transfers', function (Blueprint $table) {
            $table->foreignId('undo_transfer_id')->nullable()->after('reversal_transfer_id')
                ->constrained('stock_transfers')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('stock_transfers', function (Blueprint $table) {
            $table->dropConstrainedForeignId('undo_transfer_id');
        });
    }
};
