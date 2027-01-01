<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Indexes for the webhook page, which lists a webhook's newest deliveries,
 * and for webhooks:prune, which looks for deliveries by age alone.
 */
return new class extends Migration
{
    private const NEWEST = 'webhook_deliveries_webhook_created_idx';

    private const AGE = 'webhook_deliveries_created_idx';

    public function up(): void
    {
        // By columns: a host that already added the same index under another
        // name must not get a second one on this fast-growing table.
        if (! Schema::hasIndex('webhook_deliveries', ['webhook_id', 'created_at'])) {
            Schema::table('webhook_deliveries', fn (Blueprint $table) => $table->index(['webhook_id', 'created_at'], self::NEWEST));
        }

        if (! Schema::hasIndex('webhook_deliveries', ['created_at'])) {
            Schema::table('webhook_deliveries', fn (Blueprint $table) => $table->index(['created_at'], self::AGE));
        }
    }

    public function down(): void
    {
        if (Schema::hasIndex('webhook_deliveries', self::NEWEST)) {
            Schema::table('webhook_deliveries', fn (Blueprint $table) => $table->dropIndex(self::NEWEST));
        }

        if (Schema::hasIndex('webhook_deliveries', self::AGE)) {
            Schema::table('webhook_deliveries', fn (Blueprint $table) => $table->dropIndex(self::AGE));
        }
    }
};
