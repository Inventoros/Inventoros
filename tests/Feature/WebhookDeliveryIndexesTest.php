<?php

declare(strict_types=1);

namespace Tests\Feature;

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
}
