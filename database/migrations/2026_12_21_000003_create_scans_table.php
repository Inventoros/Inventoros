<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Every committed scan and what it did: the history the station shows, the
 * record undo works from, and the idempotency ledger. `client_id` is the
 * identifier the station gives each scan, unique per organization, so a
 * retried or double-submitted scan returns the first result instead of
 * applying twice. `effect_type`/`effect_id` name the core record the scan
 * created (a stock adjustment, an adjustment request, a stock transfer).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('scans', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('scan_session_id')->nullable()->constrained('scan_sessions')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('client_id', 64)->nullable();
            $table->string('workflow', 20);
            $table->string('action', 30);
            $table->string('outcome', 20);
            $table->string('code')->nullable();
            $table->unsignedBigInteger('product_id')->nullable();
            $table->unsignedBigInteger('product_variant_id')->nullable();
            $table->unsignedBigInteger('location_id')->nullable();
            $table->unsignedBigInteger('to_location_id')->nullable();
            $table->integer('quantity')->default(0);
            $table->string('message', 500)->nullable();
            $table->string('effect_type', 60)->nullable();
            $table->unsignedBigInteger('effect_id')->nullable();
            $table->json('undo_data')->nullable();
            $table->unsignedBigInteger('undo_of_id')->nullable();
            $table->timestamp('undone_at')->nullable();
            $table->unsignedBigInteger('undone_by')->nullable();
            $table->timestamps();

            $table->unique(['organization_id', 'client_id'], 'scans_org_client_uq');
            $table->index(['organization_id', 'created_at'], 'scans_org_created_idx');
            $table->index(['scan_session_id', 'id'], 'scans_session_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('scans');
    }
};
