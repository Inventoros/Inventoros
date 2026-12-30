<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Auth\Organization;
use App\Models\Customer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Api\Concerns\BuildsApiFixtures;
use Tests\TestCase;

/**
 * The product and customer pages do not carry the organization record
 * (approval thresholds, backorder settings, the marketplace account): those
 * belong to the settings pages.
 */
final class RawOrganizationExposureTest extends TestCase
{
    use BuildsApiFixtures, RefreshDatabase;

    private Organization $org;

    protected function setUp(): void
    {
        parent::setUp();
        $this->markInstalled();
        $this->withoutVite();

        $this->org = $this->makeOrganization('Acme');
        $this->org->forceFill([
            'settings' => ['approvals' => ['purchase_order_value_threshold' => 4321]],
            'marketplace_account' => ['name' => 'Market Owner', 'email' => 'market-secret@owner.test'],
        ])->save();
    }

    public function test_the_product_page_does_not_send_the_organization(): void
    {
        $product = $this->makeProduct($this->org, ['release_date' => now()->addDays(10)->toDateString()]);

        $this->actingAs($this->makeMember($this->org, ['view_products']))
            ->get(route('products.show', $product))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->missing('product.organization'))
            ->assertDontSee('market-secret@owner.test', false)
            ->assertDontSee('4321', false);
    }

    public function test_the_customer_page_does_not_send_the_organization(): void
    {
        $customer = Customer::create(['organization_id' => $this->org->id, 'name' => 'Casey Co']);

        $this->actingAs($this->makeMember($this->org, ['view_customers']))
            ->get(route('customers.show', $customer))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->missing('customer.organization'))
            ->assertDontSee('market-secret@owner.test', false)
            ->assertDontSee('4321', false);
    }
}
