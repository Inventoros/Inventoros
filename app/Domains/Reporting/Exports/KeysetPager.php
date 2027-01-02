<?php

declare(strict_types=1);

namespace App\Domains\Reporting\Exports;

use Generator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * Reads an export's query one page at a time, by key rather than by offset:
 * each page continues after the last row of the one before, in the query's
 * own order. Rows added or deleted while an export runs therefore cannot
 * shift the pages: a row is read at most once, and one that exists and
 * matches for the whole export exactly once. For that the order must end in
 * the model's key, and the columns before it must not change once a row is
 * created.
 */
final class KeysetPager
{
    /** The page size Laravel Excel uses when none is configured. */
    public const DEFAULT_CHUNK_SIZE = 1000;

    /**
     * The query's rows in its own order, one page at a time. lazy() would page
     * by offset, and lazyById() would reorder the rows.
     *
     * @return Generator<int, Model>
     */
    public static function rows(mixed $query, int $chunkSize): Generator
    {
        if (! $query instanceof Builder || $query->getQuery()->limit !== null || $query->getQuery()->offset !== null) {
            throw new LogicException('Keyset paging needs an Eloquent query without a limit or offset.');
        }

        // A page of no rows would never reach the end.
        if ($chunkSize < 1) {
            $chunkSize = self::DEFAULT_CHUNK_SIZE;
        }

        $keys = self::orderKeys($query);
        $model = $query->getModel();

        // Each row carries the values it was ordered by, read in the same
        // query and as the database holds them.
        $query = clone $query;

        if ($query->getQuery()->columns === null) {
            $query->select($model->qualifyColumn('*'));
        }

        foreach ($keys as $index => [$column]) {
            $query->addSelect("{$column} as export_key_{$index}");
        }

        // PostgreSQL sorts NULL above every value, the others below.
        $nullsAreLargest = $query->getQuery()->getConnection()->getDriverName() === 'pgsql';
        $after = null;

        do {
            $page = clone $query;

            if ($after !== null) {
                $page->where(fn (Builder $q) => self::whereAfter($q, $keys, $after, $nullsAreLargest));
            }

            $models = $page->limit($chunkSize)->get();
            $last = $models->last();

            if ($last !== null) {
                $attributes = $last->getAttributes();
                $after = array_map(fn (int $index) => $attributes["export_key_{$index}"], array_keys($keys));
            }

            yield from $models->all();
        } while ($models->count() === $chunkSize);
    }

    /**
     * The query's ORDER BY as (column, descending) pairs, ending in the key.
     *
     * @param  Builder<Model>  $query
     * @return array<int, array{0: string, 1: bool}>
     */
    private static function orderKeys(Builder $query): array
    {
        $model = $query->getModel();
        $keys = [];

        foreach ($query->getQuery()->orders ?? [] as $order) {
            if (! is_string($order['column'] ?? null)) {
                throw new LogicException('Keyset paging only pages by plain order columns.');
            }

            $column = str_contains($order['column'], '.') ? $order['column'] : $model->qualifyColumn($order['column']);
            $keys[] = [$column, $order['direction'] === 'desc'];
        }

        if ($keys === [] || $keys[array_key_last($keys)][0] !== $model->getQualifiedKeyName()) {
            throw new LogicException('Keyset paging needs an order that ends in the key.');
        }

        return $keys;
    }

    /**
     * Keep the rows that sort after the one with these values: past it in the
     * first column, or equal there and past it in the next, and so on.
     *
     * @param  Builder<Model>  $query
     * @param  array<int, array{0: string, 1: bool}>  $keys
     * @param  array<int, mixed>  $values
     */
    private static function whereAfter(Builder $query, array $keys, array $values, bool $nullsAreLargest): void
    {
        [$column, $descending] = $keys[0];
        $value = $values[0];
        $nullsLast = $descending !== $nullsAreLargest;
        $tied = count($keys) > 1;

        if ($value !== null) {
            $query->where($column, $descending ? '<' : '>', $value);

            if ($nullsLast) {
                $query->orWhereNull($column);
            }
        } elseif (! $nullsLast) {
            $query->whereNotNull($column);
        } elseif (! $tied) {
            // Nothing sorts after a trailing NULL (a key is never NULL).
            $query->whereRaw('0 = 1');
        }

        if ($tied) {
            $query->orWhere(function (Builder $q) use ($column, $value, $keys, $values, $nullsAreLargest) {
                $q->where($column, $value)
                    ->where(fn (Builder $next) => self::whereAfter($next, array_slice($keys, 1), array_slice($values, 1), $nullsAreLargest));
            });
        }
    }
}
