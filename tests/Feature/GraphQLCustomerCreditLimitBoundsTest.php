<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Customer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Api\Concerns\BuildsApiFixtures;
use Tests\TestCase;

/**
 * A customer's credit limit is decimal(12, 2). GraphQL took any size, which
 * MySQL and PostgreSQL refuse with a database error; it is now bounded as on
 * the web form and REST.
 */
final class GraphQLCustomerCreditLimitBoundsTest extends TestCase
{
    use BuildsApiFixtures, RefreshDatabase;

    public function test_create_and_update_customer_refuse_a_credit_limit_the_column_cannot_hold(): void
    {
        $this->markInstalled();
        $org = $this->makeOrganization('Acme');
        Sanctum::actingAs($this->makeAdmin($org), ['*']);

        $create = $this->postJson('/graphql', ['query' => 'mutation { createCustomer(name: "Big", credit_limit: 10000000000) { id } }']);
        $this->assertSame('validation', $create->json('errors.0.message'));
        $this->assertArrayHasKey('credit_limit', $create->json('errors.0.extensions.validation'));
        $this->assertSame(0, Customer::count());

        $id = $this->postJson('/graphql', ['query' => 'mutation { createCustomer(name: "Fine", credit_limit: 9999999999.99) { id } }'])
            ->json('data.createCustomer.id');
        $this->assertNotNull($id);

        $update = $this->postJson('/graphql', ['query' => "mutation { updateCustomer(id: {$id}, credit_limit: 10000000000) { id } }"]);
        $this->assertSame('validation', $update->json('errors.0.message'));
        $this->assertArrayHasKey('credit_limit', $update->json('errors.0.extensions.validation'));
    }
}
