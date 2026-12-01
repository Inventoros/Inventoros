<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Support\CurrencyTotals;
use PHPUnit\Framework\TestCase;

class CurrencyTotalsTest extends TestCase
{
    public function test_breakdown_keeps_a_currency_that_has_counts_but_no_value(): void
    {
        $rows = CurrencyTotals::breakdown([
            ['currency' => 'USD', 'items' => 1, 'value' => '5.00'],
            ['currency' => 'EUR', 'items' => 2, 'value' => '0'],
        ], 'USD', ['value'], ['items']);

        $this->assertSame([
            ['currency' => 'USD', 'items' => 1, 'value' => 5.0],
            ['currency' => 'EUR', 'items' => 2, 'value' => 0.0],
        ], $rows);
    }

    public function test_breakdown_leaves_out_a_currency_with_nothing_in_it(): void
    {
        $rows = CurrencyTotals::breakdown([
            ['currency' => 'EUR', 'items' => 0, 'value' => 0],
        ], 'USD', ['value'], ['items']);

        $this->assertSame([['currency' => 'USD', 'items' => 0, 'value' => 0.0]], $rows);
    }
}
