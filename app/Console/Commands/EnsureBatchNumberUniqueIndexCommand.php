<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domains\Stock\Support\BatchNumberUniqueIndex;
use Illuminate\Console\Command;

/**
 * Adds the per-product unique index on batch numbers that the upgrade left
 * out because the install held duplicates. Lists the duplicates that remain
 * and fails until they are renamed.
 */
class EnsureBatchNumberUniqueIndexCommand extends Command
{
    /**
     * @var string
     */
    protected $signature = 'inventoros:batches:ensure-unique-index';

    /**
     * @var string
     */
    protected $description = 'Add the unique index on batch numbers per product once no duplicates remain';

    public function handle(): int
    {
        if (BatchNumberUniqueIndex::exists()) {
            $this->info('The unique index on batch numbers already exists. Nothing to do.');

            return self::SUCCESS;
        }

        $duplicates = BatchNumberUniqueIndex::ensure();

        if ($duplicates !== []) {
            $this->error('These batch numbers are used more than once on the same product. Rename the batches listed '
                .'(PUT /api/v1/products/{product}/batches/{batch} with a new batch_number), then run this command again:');

            foreach (BatchNumberUniqueIndex::describe($duplicates) as $line) {
                $this->line("  {$line}");
            }

            return self::FAILURE;
        }

        $this->info('Added the unique index on batch numbers per product.');

        return self::SUCCESS;
    }
}
