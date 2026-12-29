<?php

declare(strict_types=1);

namespace Tests\Feature\Security;

use App\Domains\Organizations\Models\Organization;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * PostgreSQL cancels the whole transaction when one statement fails, so a
 * security event that cannot be written must not take the caller's work with it.
 */
final class SecurityLogTransactionTest extends TestCase
{
    use RefreshDatabase;

    public function test_permanently_deleting_an_organization_leaves_the_transaction_usable(): void
    {
        $organization = Organization::factory()->create();
        $other = Organization::factory()->create();

        DB::transaction(function () use ($organization, $other): void {
            $organization->forceDelete();
            $other->update(['name' => 'Renamed after the deletion']);
        });

        $this->assertDatabaseMissing('organizations', ['id' => $organization->id]);
        $this->assertDatabaseHas('organizations', ['id' => $other->id, 'name' => 'Renamed after the deletion']);
    }
}
