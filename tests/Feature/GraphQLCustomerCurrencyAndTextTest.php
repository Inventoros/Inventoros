<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Customer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Api\Concerns\BuildsApiFixtures;
use Tests\TestCase;

/**
 * A customer's currency preselects the order form's, so GraphQL takes only
 * a currency orders can be placed in (stored in capitals), as the web form
 * and REST do. Addresses and notes take the web form's 16,000 characters.
 */
final class GraphQLCustomerCurrencyAndTextTest extends TestCase
{
    use BuildsApiFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->markInstalled();
        Sanctum::actingAs($this->makeAdmin($this->makeOrganization('Acme')), ['*']);
    }

    private function gql(string $query): TestResponse
    {
        return $this->postJson('/graphql', ['query' => $query]);
    }

    public function test_an_unknown_currency_is_refused_and_a_known_one_is_stored_in_capitals(): void
    {
        $refused = $this->gql('mutation { createCustomer(name: "X", currency: "xyz") { id } }');
        $this->assertSame('validation', $refused->json('errors.0.message'));
        $this->assertArrayHasKey('currency', $refused->json('errors.0.extensions.validation'));
        $this->assertSame(0, Customer::count());

        $id = $this->gql('mutation { createCustomer(name: "Y", currency: " eur") { id currency } }')
            ->assertJsonPath('data.createCustomer.currency', 'EUR')
            ->json('data.createCustomer.id');

        $update = $this->gql("mutation { updateCustomer(id: {$id}, currency: \"xyz\") { id } }");
        $this->assertArrayHasKey('currency', $update->json('errors.0.extensions.validation'));

        // A customer saved earlier with another code keeps it.
        Customer::whereKey($id)->update(['currency' => 'XYZ']);
        $this->gql("mutation { updateCustomer(id: {$id}, name: \"Z\", currency: \"XYZ\") { id name } }")
            ->assertJsonPath('data.updateCustomer.name', 'Z');
    }

    public function test_addresses_and_notes_take_the_web_forms_length(): void
    {
        $fits = str_repeat('a', 16000);
        $this->gql("mutation { createCustomer(name: \"Long\", notes: \"{$fits}\", billing_address: \"{$fits}\") { id } }")
            ->assertJsonPath('data.createCustomer.id', fn ($id) => $id !== null);

        $long = str_repeat('a', 16001);
        $refused = $this->gql("mutation { createCustomer(name: \"Longer\", shipping_address: \"{$long}\") { id } }");
        $this->assertArrayHasKey('shipping_address', $refused->json('errors.0.extensions.validation'));
    }
}
