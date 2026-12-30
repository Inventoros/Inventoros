<?php

declare(strict_types=1);

namespace Tests\Feature\Portal;

use App\Models\Auth\OrganizationMembership;
use App\Models\CustomerContact;
use App\Services\Portal\PortalInvitationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * A portal contact shows a customer's orders, payments and invoices, so an
 * address belonging to a member of the organization is refused as one: the
 * member would read through the portal what their role does not show them.
 */
class PortalContactMemberEmailTest extends TestCase
{
    use BuildsPortalFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->markInstalled();
        Mail::fake();
    }

    public function test_staff_cannot_invite_their_own_address_in_any_case(): void
    {
        $org = $this->makeOrganization('Acme Wholesale');
        $staff = $this->makeStaffWithPermissions($org, 'rep@example.test', ['view_customers', 'edit_customers']);
        $customer = $this->makeCustomer($org, 'Buyer Ltd');

        $this->actingAs($staff)
            ->from(route('customers.show', $customer))
            ->post(route('customers.contacts.store', $customer), ['name' => 'Me', 'email' => 'Rep@Example.TEST'])
            ->assertSessionHasErrors('email');

        $this->assertSame(0, CustomerContact::count());
        Mail::assertNothingQueued();
    }

    public function test_an_added_member_of_the_organization_is_refused_too(): void
    {
        $org = $this->makeOrganization('Acme Wholesale');
        $home = $this->makeOrganization('Elsewhere Ltd');
        $staff = $this->makeStaffWithPermissions($org, 'rep@example.test', ['view_customers', 'edit_customers']);
        $guest = $this->makeStaff($home, 'guest@elsewhere.test');
        OrganizationMembership::create(['organization_id' => $org->id, 'user_id' => $guest->id, 'role' => 'member']);
        $customer = $this->makeCustomer($org, 'Buyer Ltd');

        $this->actingAs($staff)
            ->post(route('customers.contacts.store', $customer), ['name' => 'Guest', 'email' => 'guest@elsewhere.test'])
            ->assertSessionHasErrors('email');

        $this->assertSame(0, CustomerContact::count());
    }

    public function test_a_member_of_another_organization_may_still_be_a_contact(): void
    {
        $org = $this->makeOrganization('Acme Wholesale');
        $other = $this->makeOrganization('Buyer Co');
        $staff = $this->makeStaffWithPermissions($org, 'rep@example.test', ['view_customers', 'edit_customers']);
        $this->makeStaff($other, 'buyer@buyer.test');
        $customer = $this->makeCustomer($org, 'Buyer Ltd');

        $this->actingAs($staff)
            ->post(route('customers.contacts.store', $customer), ['name' => 'Buyer', 'email' => 'buyer@buyer.test'])
            ->assertSessionHasNoErrors();

        $this->assertSame(1, CustomerContact::count());
    }

    public function test_resending_to_an_existing_contact_with_a_member_address_is_refused(): void
    {
        $org = $this->makeOrganization('Acme Wholesale');
        $staff = $this->makeStaffWithPermissions($org, 'rep@example.test', ['view_customers', 'edit_customers']);
        $customer = $this->makeCustomer($org, 'Buyer Ltd');
        $contact = $this->makeContact($customer, 'rep@example.test');

        $this->expectException(ValidationException::class);
        try {
            app(PortalInvitationService::class)->send($contact, $staff);
        } finally {
            Mail::assertNothingQueued();
        }
    }

    public function test_the_resend_button_explains_the_refusal(): void
    {
        $org = $this->makeOrganization('Acme Wholesale');
        $staff = $this->makeStaffWithPermissions($org, 'rep@example.test', ['view_customers', 'edit_customers']);
        $customer = $this->makeCustomer($org, 'Buyer Ltd');
        $contact = $this->makeContact($customer, 'REP@example.test', 'secret', ['password' => null, 'activated_at' => null]);

        $this->actingAs($staff)
            ->post(route('customers.contacts.resend', [$customer, $contact]))
            ->assertRedirect()
            ->assertSessionHas('error', 'This address belongs to a member of your organization and cannot be a portal contact.');

        Mail::assertNothingQueued();
    }
}
