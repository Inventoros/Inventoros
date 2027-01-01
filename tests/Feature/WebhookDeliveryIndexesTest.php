<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Every event sends a delivery row, so the table grows fast. The webhook
 * page lists a webhook's newest deliveries and webhooks:prune looks for
 * rows by age alone; both need an index, or each scans the whole table.
 */
final class WebhookDeliveryIndexesTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return list<list<string>>
     */
    private function indexedColumns(): array
    {
        return collect(Schema::getIndexes('webhook_deliveries'))
            ->map(fn (array $index): array => array_values($index['columns']))
            ->all();
    }

    public function test_a_webhooks_newest_deliveries_are_indexed(): void
    {
        $this->assertContains(['webhook_id', 'created_at'], $this->indexedColumns());
    }

    public function test_deliveries_are_indexed_by_age_for_pruning(): void
    {
        $this->assertContains(['created_at'], $this->indexedColumns());
    }

    public function test_the_migration_does_not_add_an_index_a_host_already_has(): void
    {
        $migration = require database_path('migrations/2026_12_31_400001_index_webhook_deliveries_by_age.php');
        $migration->down();
        // The same indexes, added earlier by hand under other names.
        Schema::table('webhook_deliveries', function (Blueprint $table): void {
            $table->index(['webhook_id', 'created_at'], 'host_deliveries_newest');
            $table->index(['created_at'], 'host_deliveries_age');
        });

        $migration->up();

        $counts = array_count_values(array_map(fn (array $columns): string => implode(',', $columns), $this->indexedColumns()));
        $this->assertSame(1, $counts['webhook_id,created_at']);
        $this->assertSame(1, $counts['created_at']);
    }
}
