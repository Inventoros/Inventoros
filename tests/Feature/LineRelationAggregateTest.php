<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Order\Order;
use App\Models\Purchasing\PurchaseOrder;
use App\Models\Shipping\Shipment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The line relations are ordered by id. An aggregate over one must not carry
 * that ORDER BY: PostgreSQL rejects an ungrouped column beside count(*).
 */
class LineRelationAggregateTest extends TestCase
{
    use RefreshDatabase;

    /** @return array<string, array{class-string}> */
    public static function documents(): array
    {
        return [
            'order' => [Order::class],
            'purchase order' => [PurchaseOrder::class],
            'shipment' => [Shipment::class],
        ];
    }

    /** @param class-string<Order|PurchaseOrder|Shipment> $class */
    #[DataProvider('documents')]
    public function test_aggregates_over_the_lines_are_not_ordered(string $class): void
    {
        $document = (new $class)->forceFill(['id' => 1]);
        $document->exists = true;

        DB::enableQueryLog();
        $document->items()->count();
        $document->items()->sum('id');
        $document->items()->max('id');
        $queries = array_column(DB::getQueryLog(), 'query');

        $this->assertCount(3, $queries);
        foreach ($queries as $sql) {
            $this->assertStringNotContainsStringIgnoringCase('order by', $sql);
        }
    }

    /** @param class-string<Order|PurchaseOrder|Shipment> $class */
    #[DataProvider('documents')]
    public function test_counting_and_filtering_by_lines_are_not_ordered(string $class): void
    {
        DB::enableQueryLog();
        $class::query()->withCount('items')->get();
        $class::query()->whereHas('items')->get();
        $queries = array_column(DB::getQueryLog(), 'query');

        $this->assertCount(2, $queries);
        foreach ($queries as $sql) {
            $this->assertStringNotContainsStringIgnoringCase('order by', $sql);
        }
    }
}
