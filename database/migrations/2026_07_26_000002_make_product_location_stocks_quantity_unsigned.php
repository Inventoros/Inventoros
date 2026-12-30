<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * A per-location bin can never legitimately hold a negative quantity — every
 * write path guards against over-drawing. Make the column unsigned so the
 * database rejects a negative bin (a symptom of a stock bug) rather than
 * silently storing it. (No-op on engines without unsigned integers; a real
 * backstop on MySQL.)
 *
 * On MySQL and MariaDB the change fails while any bin is negative, which
 * stopped the upgrade. Those bins are set to 0 first, and each one is logged
 * (bin, organization, product, location and the old quantity) so it can be
 * recounted by hand. SQLite and PostgreSQL keep their values: nothing changes
 * there.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            $this->clampNegativeBins();
        }

        Schema::table('product_location_stocks', function (Blueprint $table) {
            $table->unsignedInteger('quantity')->default(0)->change();
        });
    }

    public function down(): void
    {
        Schema::table('product_location_stocks', function (Blueprint $table) {
            $table->integer('quantity')->default(0)->change();
        });
    }

    private function clampNegativeBins(): void
    {
        DB::table('product_location_stocks')
            ->where('quantity', '<', 0)
            ->orderBy('id')
            ->get(['id', 'organization_id', 'product_id', 'location_id', 'quantity'])
            ->each(function (object $bin): void {
                Log::warning('Stock bin quantity was negative and is set to 0 so the column can become unsigned; recount this product at this location.', [
                    'product_location_stock_id' => (int) $bin->id,
                    'organization_id' => (int) $bin->organization_id,
                    'product_id' => (int) $bin->product_id,
                    'location_id' => (int) $bin->location_id,
                    'old_quantity' => (int) $bin->quantity,
                ]);

                DB::table('product_location_stocks')->where('id', $bin->id)->update(['quantity' => 0]);
            });
    }
};
