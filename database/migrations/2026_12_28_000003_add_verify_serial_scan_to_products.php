<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Whether Verify at the scan station asks for the serial of a serial-tracked
 * product: null (the default) or "required" asks for it, "optional" also
 * accepts the product's plain barcode.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->string('verify_serial_scan', 16)->nullable()->after('tracking_type');
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn('verify_serial_scan');
        });
    }
};
