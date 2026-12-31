<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Warehouses\WarehouseAccessFixture;
use Tests\TestCase;

/**
 * docs/api/README.md promises an `error` code on every REST error. The
 * answers the framework renders itself (no token, an unknown route-bound
 * id, a warehouse refusal) used to carry only a message.
 */
class ApiErrorEnvelopeTest extends TestCase
{
    use RefreshDatabase, WarehouseAccessFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWarehouseAccess();
    }

    public function test_a_missing_token_is_unauthenticated(): void
    {
        $this->getJson('/api/v1/orders')
            ->assertUnauthorized()
            ->assertJsonPath('error', 'unauthenticated');
    }

    public function test_an_unknown_route_bound_id_is_not_found(): void
    {
        Sanctum::actingAs($this->admin, ['*']);

        $this->getJson('/api/v1/orders/999999')
            ->assertNotFound()
            ->assertJsonPath('error', 'not_found');
        $this->getJson('/api/v1/customers/999999')
            ->assertNotFound()
            ->assertJsonPath('error', 'not_found');
    }

    public function test_a_warehouse_refusal_is_forbidden(): void
    {
        Sanctum::actingAs($this->restricted, ['*']);

        $this->getJson("/api/v1/warehouses/{$this->warehouseB->id}")
            ->assertForbidden()
            ->assertJsonPath('error', 'forbidden')
            ->assertJsonPath('message', 'You do not have access to this warehouse.');
    }

    public function test_a_code_set_by_the_controller_is_kept(): void
    {
        Sanctum::actingAs($this->restricted, ['*']);

        $this->getJson('/api/v1/orders')
            ->assertForbidden()
            ->assertJsonPath('error', 'forbidden');
    }
}
