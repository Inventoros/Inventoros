<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Support\HookManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Tests\TestCase;

/**
 * A plugin hook that fails inside a core transaction rolls back only its own
 * work. On PostgreSQL a failed statement aborts the whole transaction unless
 * it ran in a savepoint, so without one the core write after the hook fails.
 */
class HookManagerSavepointTest extends TestCase
{
    use RefreshDatabase;

    private function row(string $key): void
    {
        DB::table('cache')->insert(['key' => $key, 'value' => 'x', 'expiration' => 0]);
    }

    private function exists(string $key): bool
    {
        return DB::table('cache')->where('key', $key)->exists();
    }

    public function test_a_failing_action_rolls_back_only_its_own_writes_inside_a_transaction(): void
    {
        Log::spy();
        $hooks = new HookManager;
        $hooks->addAction('order_created', function () {
            $this->row('plugin-a');
            throw new RuntimeException('plugin failed');
        }, 10);
        $hooks->addAction('order_created', fn () => DB::select('select * from plugin_table_that_does_not_exist'), 20);
        $hooks->addAction('order_created', fn () => $this->row('plugin-b'), 30);

        DB::transaction(function () use ($hooks) {
            $this->row('core-before');
            $hooks->doAction('order_created');
            $this->row('core-after');
        });

        $this->assertTrue($this->exists('core-before'));
        $this->assertTrue($this->exists('core-after'));
        $this->assertTrue($this->exists('plugin-b'));
        $this->assertFalse($this->exists('plugin-a'));
        Log::shouldHaveReceived('error')->twice();
    }

    public function test_a_failing_filter_rolls_back_only_its_own_writes_inside_a_transaction(): void
    {
        Log::spy();
        $hooks = new HookManager;
        $hooks->addFilter('order_total_calculation', function (array $totals) {
            $this->row('plugin-filter');
            DB::select('select * from plugin_table_that_does_not_exist');

            return ['total' => 0];
        }, 10);
        $hooks->addFilter('order_total_calculation', fn (array $totals) => $totals + ['seen' => true], 20);

        $result = DB::transaction(function () use ($hooks) {
            $totals = $hooks->applyFilters('order_total_calculation', ['total' => 100]);
            $this->row('core-after');

            return $totals;
        });

        $this->assertSame(['total' => 100, 'seen' => true], $result);
        $this->assertTrue($this->exists('core-after'));
        $this->assertFalse($this->exists('plugin-filter'));
    }
}
