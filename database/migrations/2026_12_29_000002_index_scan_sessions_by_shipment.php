<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The station looks up pick sessions by their shipment within one
 * organization (the units picked into a shipment, and the shipments that
 * left outside the station). No foreign key: a shipment can be deleted and
 * the station treats a missing shipment as gone.
 */
return new class extends Migration
{
    private const NAME = 'scan_sessions_org_shipment_idx';

    public function up(): void
    {
        if (! Schema::hasIndex('scan_sessions', self::NAME)) {
            Schema::table('scan_sessions', fn (Blueprint $table) => $table->index(['organization_id', 'shipment_id'], self::NAME));
        }
    }

    public function down(): void
    {
        if (Schema::hasIndex('scan_sessions', self::NAME)) {
            Schema::table('scan_sessions', fn (Blueprint $table) => $table->dropIndex(self::NAME));
        }
    }
};
