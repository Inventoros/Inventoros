<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Review-after approval for scan station moves.
 *
 * - approval_kind: null for an ordinary approval (the transfer waits until
 *   it is approved); 'review' for a station move that posted at once and is
 *   reviewed afterwards.
 * - reversal_transfer_id: the transfer that moved the goods back when the
 *   review was rejected. Cleared, never cascaded, if that transfer is deleted.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stock_transfers', function (Blueprint $table) {
            $table->string('approval_kind', 20)->nullable()->after('approval_notes');
            $table->foreignId('reversal_transfer_id')->nullable()->after('complete_on_approval')
                ->constrained('stock_transfers')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('stock_transfers', function (Blueprint $table) {
            $table->dropConstrainedForeignId('reversal_transfer_id');
            $table->dropColumn('approval_kind');
        });
    }
};
