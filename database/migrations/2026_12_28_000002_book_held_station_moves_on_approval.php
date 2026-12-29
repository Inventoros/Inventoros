<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Scan station moves held for approval before complete_on_approval existed
 * are booked when they are approved too, like new ones: every transfer
 * still waiting for approval that a held station scan created.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('stock_transfers')
            ->where('status', 'pending')
            ->where('approval_status', 'pending')
            ->where('complete_on_approval', false)
            ->whereExists(function ($query) {
                $query->select(DB::raw(1))
                    ->from('scans')
                    ->whereColumn('scans.effect_id', 'stock_transfers.id')
                    ->whereColumn('scans.organization_id', 'stock_transfers.organization_id')
                    ->where('scans.effect_type', 'stock_transfer')
                    ->where('scans.outcome', 'held');
            })
            ->update(['complete_on_approval' => true]);
    }

    public function down(): void
    {
        // Nothing to undo: the column goes with the migration that added it.
    }
};
