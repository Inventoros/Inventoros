<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The serials and batches scanned on a session line: one row per scan of a
 * serial (quantity 1) or of a batch (the units taken from it). A pick
 * session's units are written to the order line's allocation when the pick
 * is handed off; a verification's units are compared with the order's.
 *
 * Units of open and completed pick sessions count as confirmed for their
 * order; cancelling a session leaves its units behind but they no longer
 * count.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('scan_session_units', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('scan_session_line_id')->constrained('scan_session_lines')->cascadeOnDelete();
            $table->unsignedBigInteger('product_serial_id')->nullable();
            $table->unsignedBigInteger('product_batch_id')->nullable();
            $table->integer('quantity')->default(1);
            $table->timestamps();

            $table->index(['organization_id', 'product_serial_id'], 'scan_session_units_org_serial_idx');
            $table->index(['scan_session_line_id'], 'scan_session_units_line_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('scan_session_units');
    }
};
