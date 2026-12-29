<?php

declare(strict_types=1);

namespace App\Domains\Stock\Support;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The unique index on product_batches (organization_id, product_id,
 * batch_number): a batch number names one lot of one product.
 *
 * It is per product, not per organization, on purpose: inter-company
 * transfers copy the source lot number onto the destination product, and two
 * products can carry the same supplier lot code.
 *
 * Installs that already hold duplicates cannot take the index. The migration
 * then leaves it out and logs the duplicates instead of failing the upgrade;
 * once they are renamed, `php artisan inventoros:batches:ensure-unique-index`
 * adds it. Both go through ensure(). A batch is renamed with
 * `PUT /api/v1/products/{product}/batches/{batch}`.
 *
 * @phpstan-type Duplicate array{organization_id: int, product_id: int, sku: string|null, batch_number: string, count: int, batch_ids: list<int>}
 */
final class BatchNumberUniqueIndex
{
    public const NAME = 'product_batches_org_product_number_unique';

    private const TABLE = 'product_batches';

    private const COLUMNS = ['organization_id', 'product_id', 'batch_number'];

    public static function exists(): bool
    {
        return Schema::hasIndex(self::TABLE, self::COLUMNS, 'unique');
    }

    /**
     * The (organization, product, batch number) groups held by more than one
     * batch, with the product SKU and the ids of the batches in each group.
     * Grouped by the database, so its collation decides what counts as the
     * same number, exactly as the unique index would; the ids of a group are
     * read with the same comparison.
     *
     * @return list<Duplicate>
     */
    public static function duplicates(): array
    {
        $groups = DB::table(self::TABLE)
            ->select(self::COLUMNS)
            ->selectRaw('COUNT(*) AS duplicate_count')
            ->groupBy(self::COLUMNS)
            ->havingRaw('COUNT(*) > 1')
            ->orderBy('organization_id')
            ->orderBy('product_id')
            ->orderBy('batch_number')
            ->get();

        $skus = DB::table('products')->whereIn('id', $groups->pluck('product_id')->unique()->all())->pluck('sku', 'id');

        return $groups
            ->map(fn (object $row): array => [
                'organization_id' => (int) $row->organization_id,
                'product_id' => (int) $row->product_id,
                'sku' => isset($skus[$row->product_id]) ? (string) $skus[$row->product_id] : null,
                'batch_number' => (string) $row->batch_number,
                'count' => (int) $row->duplicate_count,
                'batch_ids' => DB::table(self::TABLE)
                    ->where('organization_id', $row->organization_id)
                    ->where('product_id', $row->product_id)
                    ->where('batch_number', $row->batch_number)
                    ->orderBy('id')
                    ->pluck('id')
                    ->map(fn ($id): int => (int) $id)
                    ->all(),
            ])
            ->values()
            ->all();
    }

    /**
     * Add the index unless it is there already or duplicates keep it out.
     * Returns the duplicates that kept it out: empty when the index is in place.
     *
     * @return list<Duplicate>
     */
    public static function ensure(): array
    {
        if (self::exists()) {
            return [];
        }

        $duplicates = self::duplicates();

        if ($duplicates === []) {
            Schema::table(self::TABLE, fn (Blueprint $table) => $table->unique(self::COLUMNS, self::NAME));
        }

        return $duplicates;
    }

    public static function drop(): void
    {
        if (Schema::hasIndex(self::TABLE, self::NAME)) {
            Schema::table(self::TABLE, fn (Blueprint $table) => $table->dropUnique(self::NAME));
        }
    }

    /**
     * One line per duplicate group, for the log and the console: the product
     * with its SKU, the number, and the ids of the batches to rename.
     *
     * @param  list<Duplicate>  $duplicates
     * @return list<string>
     */
    public static function describe(array $duplicates): array
    {
        return array_map(
            fn (array $group): string => sprintf(
                'organization %d, product %d (SKU %s): batch number "%s" is used by %d batches: batch ids %s',
                $group['organization_id'], $group['product_id'], $group['sku'] ?? '?', $group['batch_number'], $group['count'],
                implode(', ', $group['batch_ids']),
            ),
            $duplicates,
        );
    }
}
