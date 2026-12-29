<?php

declare(strict_types=1);

use App\Domains\Stock\Support\BatchNumberUniqueIndex;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Log;

/**
 * A batch number names one lot of one product: unique per (organization,
 * product, batch_number), never per organization alone.
 *
 * An install that already holds duplicate numbers on a product keeps
 * upgrading: the index is left out, the duplicates are logged, and nothing is
 * renamed (a renamed lot no longer matches its printed labels). The app still
 * refuses new duplicates. After renaming them (the log lists the batch ids;
 * `PUT /api/v1/products/{product}/batches/{batch}` renames one), run
 * `php artisan inventoros:batches:ensure-unique-index` to add the index.
 */
return new class extends Migration
{
    public function up(): void
    {
        $duplicates = BatchNumberUniqueIndex::ensure();

        if ($duplicates === []) {
            return;
        }

        $lines = BatchNumberUniqueIndex::describe($duplicates);
        $shown = array_slice($lines, 0, 20);
        $more = count($lines) - count($shown);

        Log::warning(
            'Batch numbers: the unique index on (organization, product, batch number) was not added because '
            .count($duplicates).' batch numbers are used more than once on the same product. Rename the batches listed '
            .'(PUT /api/v1/products/{product}/batches/{batch} with a new batch_number), then run '
            .'"php artisan inventoros:batches:ensure-unique-index". '
            .implode('; ', $shown).($more > 0 ? "; and {$more} more" : ''),
            ['duplicates' => $duplicates],
        );
    }

    public function down(): void
    {
        BatchNumberUniqueIndex::drop();
    }
};
