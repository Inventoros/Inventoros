<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A customer's orders are always read within one organization. MySQL already
 * indexes orders.customer_id for its foreign key; PostgreSQL and SQLite do
 * not, so a customer's order list scans every order of the organization.
 * The index is only added where no index leads with customer_id, or with
 * organization_id then customer_id.
 */
return new class extends Migration
{
    private const NAME = 'orders_org_customer_index';

    public function up(): void
    {
        $covered = collect(Schema::getIndexes('orders'))->contains(function (array $index): bool {
            $columns = array_values($index['columns']);

            return ($columns[0] ?? null) === 'customer_id'
                || array_slice($columns, 0, 2) === ['organization_id', 'customer_id'];
        });

        if (! $covered) {
            Schema::table('orders', fn (Blueprint $table) => $table->index(['organization_id', 'customer_id'], self::NAME));
        }
    }

    public function down(): void
    {
        // Only the index this migration added; never the foreign key's own.
        if (Schema::hasIndex('orders', self::NAME)) {
            Schema::table('orders', fn (Blueprint $table) => $table->dropIndex(self::NAME));
        }
    }
};
