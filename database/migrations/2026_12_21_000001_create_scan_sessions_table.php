<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A scan session: one operator working one workflow (receive, move, adjust,
 * pick, verify, count, identify, locate), optionally against one core
 * document (a purchase order, an order, a shipment or a stock audit).
 *
 * A pick session is the picking record: its lines hold the picked quantity
 * per order line, and completing it hands the picked lines to a core shipment.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('scan_sessions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('workflow', 20);
            $table->string('status', 20)->default('open');
            $table->string('reference_type', 30)->nullable();
            $table->unsignedBigInteger('reference_id')->nullable();
            $table->string('reference_label')->nullable();
            $table->unsignedBigInteger('shipment_id')->nullable();
            $table->json('summary')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            $table->index(['organization_id', 'user_id', 'status'], 'scan_sessions_org_user_idx');
            $table->index(['organization_id', 'reference_type', 'reference_id'], 'scan_sessions_ref_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('scan_sessions');
    }
};
