<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Running quantities inside a session: picked units per order line, scanned
 * units per expected line when verifying, and counted units per audit line.
 * One row per (session, line key); `expected` is what the core document asks
 * for, `quantity` what was scanned.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('scan_session_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('scan_session_id')->constrained('scan_sessions')->cascadeOnDelete();
            $table->string('line_key', 80);
            $table->unsignedBigInteger('source_id')->nullable();
            $table->unsignedBigInteger('product_id')->nullable();
            $table->unsignedBigInteger('product_variant_id')->nullable();
            $table->unsignedBigInteger('location_id')->nullable();
            $table->string('label')->nullable();
            $table->integer('expected')->default(0);
            $table->integer('quantity')->default(0);
            $table->timestamps();

            $table->unique(['scan_session_id', 'line_key'], 'scan_session_lines_session_key_uq');
            $table->index(['organization_id', 'product_id'], 'scan_session_lines_org_product_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('scan_session_lines');
    }
};
