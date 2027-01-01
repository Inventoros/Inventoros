<?php

namespace Tests\Feature;

use App\Models\Auth\Organization;
use App\Models\Customer;
use App\Models\Role;
use App\Models\System\SystemSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CustomerControllerTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;

    protected User $viewOnlyUser;

    protected Organization $organization;

    protected function setUp(): void
    {
        parent::setUp();

        SystemSetting::set('installed', true, 'boolean');

        $this->organization = Organization::create([
            'name' => 'Test Organization',
            'email' => 'test@organization.com',
            'currency' => 'USD',
            'timezone' => 'UTC',
        ]);

        $this->admin = User::create([
            'name' => 'Admin User',
            'email' => 'admin@test.com',
            'password' => bcrypt('password'),
            'organization_id' => $this->organization->id,
        ]);
        $this->admin->forceFill(['role' => 'admin'])->save();

        $this->viewOnlyUser = User::create([
            'name' => 'View Only User',
            'email' => 'viewer@test.com',
            'password' => bcrypt('password'),
            'organization_id' => $this->organization->id,
        ]);
        $this->viewOnlyUser->forceFill(['role' => 'viewer'])->save();

        $this->createSystemRoles();
    }

    protected function createSystemRoles(): void
    {
        $adminRole = Role::firstOrCreate(
            ['slug' => 'system-administrator'],
            [
                'name' => 'Administrator',
                'is_system' => true,
                'permissions' => [
                    'view_customers', 'create_customers', 'edit_customers', 'delete_customers',
                ],
            ]
        );

        $viewerRole = Role::firstOrCreate(
            ['slug' => 'system-viewer'],
            [
                'name' => 'Viewer',
                'is_system' => true,
                'permissions' => ['view_customers'],
            ]
        );

        $this->admin->roles()->syncWithoutDetaching([$adminRole->id]);
        $this->viewOnlyUser->roles()->syncWithoutDetaching([$viewerRole->id]);
    }

    protected function createCustomer(array $attributes = []): Customer
    {
        return Customer::create(array_merge([
            'organization_id' => $this->organization->id,
            'name' => 'Test Customer',
            'email' => 'customer@test.com',
            'phone' => '555-1234',
            'is_active' => true,
        ], $attributes));
    }

    public function test_admin_can_view_customers_list(): void
    {
        $response = $this->actingAs($this->admin)
            ->get(route('customers.index'));

        $response->assertStatus(200);
    }

    public function test_admin_can_view_create_customer_form(): void
    {
        $response = $this->actingAs($this->admin)
            ->get(route('customers.create'));

        $response->assertStatus(200);
    }

    public function test_admin_can_create_customer(): void
    {
        $customerData = [
            'name' => 'New Customer',
            'email' => 'newcustomer@test.com',
            'phone' => '555-9999',
        ];

        $response = $this->actingAs($this->admin)
            ->post(route('customers.store'), $customerData);

        $response->assertRedirect(route('customers.index'));

        $this->assertDatabaseHas('customers', [
            'name' => 'New Customer',
            'organization_id' => $this->organization->id,
        ]);
    }

    public function test_admin_can_view_customer(): void
    {
        $customer = $this->createCustomer();

        $response = $this->actingAs($this->admin)
            ->get(route('customers.show', $customer));

        $response->assertStatus(200);
    }

    public function test_admin_can_view_edit_customer_form(): void
    {
        $customer = $this->createCustomer();

        $response = $this->actingAs($this->admin)
            ->get(route('customers.edit', $customer));

        $response->assertStatus(200);
    }

    public function test_admin_can_update_customer(): void
    {
        $customer = $this->createCustomer();

        $response = $this->actingAs($this->admin)
            ->put(route('customers.update', $customer), [
                'name' => 'Updated Customer',
                'email' => $customer->email,
            ]);

        $response->assertRedirect(route('customers.index'));

        $this->assertDatabaseHas('customers', [
            'id' => $customer->id,
            'name' => 'Updated Customer',
        ]);
    }

    public function test_admin_can_delete_customer(): void
    {
        $customer = $this->createCustomer();

        $response = $this->actingAs($this->admin)
            ->delete(route('customers.destroy', $customer));

        $response->assertRedirect(route('customers.index'));

        $this->assertSoftDeleted('customers', [
            'id' => $customer->id,
        ]);
    }

    public function test_view_only_user_cannot_create_customer(): void
    {
        $response = $this->actingAs($this->viewOnlyUser)
            ->get(route('customers.create'));

        $response->assertStatus(403);
    }

    public function test_view_only_user_cannot_delete_customer(): void
    {
        $customer = $this->createCustomer();

        $response = $this->actingAs($this->viewOnlyUser)
            ->delete(route('customers.destroy', $customer));

        $response->assertStatus(403);
    }

    public function test_guest_cannot_view_customers_list(): void
    {
        $response = $this->get(route('customers.index'));

        $response->assertRedirect(route('login'));
    }

    public function test_customer_fields_are_bounded_by_what_their_columns_hold(): void
    {
        // credit_limit is decimal(12,2) and the address and notes columns are
        // TEXT (64 KB on MySQL): larger values failed in the database instead
        // of coming back as field errors.
        $tooLarge = [
            'credit_limit' => '10000000000',
            'billing_address' => str_repeat('a', 70000),
            'shipping_address' => str_repeat('s', 70000),
            'notes' => str_repeat('n', 70000),
        ];

        $this->actingAs($this->admin)
            ->post(route('customers.store'), ['name' => 'Oversized'] + $tooLarge)
            ->assertSessionHasErrors(array_keys($tooLarge));
        $this->assertDatabaseMissing('customers', ['name' => 'Oversized']);

        $customer = $this->createCustomer(['credit_limit' => 500]);
        $this->actingAs($this->admin)
            ->put(route('customers.update', $customer), ['name' => $customer->name] + $tooLarge)
            ->assertSessionHasErrors(array_keys($tooLarge));
        $this->assertSame('500.00', $customer->fresh()->credit_limit);

        $this->actingAs($this->admin)
            ->put(route('customers.update', $customer), ['name' => $customer->name, 'credit_limit' => '9999999999.99'])
            ->assertSessionHasNoErrors();
        $this->assertSame('9999999999.99', $customer->fresh()->credit_limit);
    }

    public function test_a_customer_currency_is_one_an_order_can_be_placed_in(): void
    {
        // The order form preselects the customer's currency. One it does not
        // offer ("XYZ", or "eur" in lower case) left every order for the
        // customer refused until someone changed the currency by hand.
        $this->actingAs($this->admin)
            ->post(route('customers.store'), ['name' => 'Odd Currency', 'currency' => 'XYZ'])
            ->assertSessionHasErrors('currency');
        $this->assertDatabaseMissing('customers', ['name' => 'Odd Currency']);

        $this->actingAs($this->admin)
            ->post(route('customers.store'), ['name' => 'Euro Buyer', 'currency' => 'eur'])
            ->assertSessionHasNoErrors();
        $this->assertDatabaseHas('customers', ['name' => 'Euro Buyer', 'currency' => 'EUR']);

        // A currency saved before this check stays accepted while it is unchanged.
        $legacy = $this->createCustomer();
        $legacy->forceFill(['currency' => 'XAU'])->save();
        $this->actingAs($this->admin)
            ->put(route('customers.update', $legacy), ['name' => 'Renamed', 'currency' => 'XAU'])
            ->assertSessionHasNoErrors();
        $this->actingAs($this->admin)
            ->put(route('customers.update', $legacy), ['name' => 'Renamed', 'currency' => 'XYZ'])
            ->assertSessionHasErrors('currency');
        $this->assertSame('XAU', $legacy->fresh()->currency);
    }

    public function test_a_long_address_or_note_saved_elsewhere_can_be_resaved_unchanged(): void
    {
        // PostgreSQL and SQLite hold TEXT past 16,000 characters, so a longer
        // value written by an import or another surface must not make the
        // edit form unsavable while it is left as it is.
        $long = str_repeat('x', 20000);
        $customer = $this->createCustomer();
        $customer->forceFill(['billing_address' => $long, 'shipping_address' => $long, 'notes' => $long])->save();

        $this->actingAs($this->admin)
            ->put(route('customers.update', $customer), ['name' => 'Renamed', 'billing_address' => $long, 'shipping_address' => $long, 'notes' => $long])
            ->assertSessionHasNoErrors();
        $this->assertSame('Renamed', $customer->fresh()->name);

        $this->actingAs($this->admin)
            ->put(route('customers.update', $customer), ['name' => 'Renamed', 'notes' => $long.'y'])
            ->assertSessionHasErrors('notes');
    }

    public function test_customer_creation_validates_required_fields(): void
    {
        $response = $this->actingAs($this->admin)
            ->post(route('customers.store'), [
                'name' => '',
            ]);

        $response->assertSessionHasErrors(['name']);
    }
}
